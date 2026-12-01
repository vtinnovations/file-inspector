<?php

/*
 * File Inspector
 *
 * Package: vtinnovations/file-inspector
 * Copyright: V&T Innovations Team
 * Licence: LGPL-3.0-or-later
 * Website: https://www.v-t.one
 */

declare(strict_types=1);

namespace Vtinnovations\FileInspector\EventListener;

use Contao\Controller;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\CoreBundle\Exception\AccessDeniedException;
use Contao\DataContainer;
use Contao\Input;
use Contao\Message;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Vtinnovations\FileInspector\Dto\EditionProfile;
use Vtinnovations\FileInspector\Dto\EditionState;
use Vtinnovations\FileInspector\Repository\EditionNotes;
use Vtinnovations\FileInspector\Service\EditionRegistrar;
use Vtinnovations\FileInspector\Service\EditionResolver;
use Vtinnovations\FileInspector\Service\HostInventory;
use Vtinnovations\FileInspector\Service\SessionEntryNotice;

/**
 * The single administration surface for this package's edition, rendered inside Contao → Settings.
 *
 * It is the only place the edition can be activated, updated or removed. The section is drawn
 * server-side from the stored record, so it always shows a real state rather than a placeholder, and
 * every button posts back into the Contao settings form — an authenticated, request-token-protected
 * backend route. Nothing here talks to the vendor from the browser.
 *
 * The key is never rendered back: only its last characters are shown, so an administrator can
 * recognise which key is installed without the page carrying it. Changing it means typing it again.
 */
class SettingsPanelListener
{
    /** The field the panel is drawn into, and the two inputs it posts. */
    public const FIELD = 'fi_license_panel';
    private const OPERATION = 'fi_lic_op';
    private const KEY_INPUT = 'fi_lic_key';

    public function __construct(
        private readonly EditionResolver $resolver,
        private readonly EditionRegistrar $registrar,
        private readonly EditionNotes $notes,
        private readonly HostInventory $hosts,
        private readonly SessionEntryNotice $entryNotice,
        private readonly Security $security,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly string $csrfTokenName,
    ) {
    }

    /**
     * Draws the section. Contao calls this while rendering the settings palette, which happens only
     * for an authenticated backend user.
     *
     * The layout mirrors the licence card the other V&T packages show on this same screen: a coloured
     * status headline, one quiet dot-separated fact line for an active licence, the key field and the
     * three actions — nothing else. Record internals nobody acts on from here (raw version numbers,
     * the matched domain, the full configured-hosts list) were dropped; a missing domain is still
     * called out because it is the one fact that explains why activation would fail.
     */
    #[AsCallback(table: 'tl_settings', target: 'fields.' . self::FIELD . '.input_field')]
    public function render(DataContainer $dc, string $xlabel = ''): string
    {
        // First entry into this package's surface in the current session: the one signal that
        // carries the key, sent server-side after the response, at most once per session.
        $this->entryNotice->claim();

        $state  = $this->resolver->state();
        $labels = $GLOBALS['TL_LANG']['tl_settings'] ?? [];

        $html = '<div class="clr widget fi-licence" id="' . self::FIELD . '" style="max-width:640px">';
        $html .= '<h3>' . $this->escape($GLOBALS['TL_LANG']['tl_settings'][self::FIELD][0] ?? 'File Inspector') . '</h3>';
        $html .= '<div style="padding:12px 15px;border:1px solid var(--content-border);border-radius:4px;background:var(--content-bg)">';
        $html .= $this->statusBlock($state, $labels);

        $html .= '<label for="ctrl_' . self::KEY_INPUT . '" style="display:block;margin:12px 0 4px"><strong>'
            . $this->escape($this->label($labels, 'fi_lic_key_input', 'Licence key')) . '</strong></label>';
        $html .= '<input type="text" name="' . self::KEY_INPUT . '" id="ctrl_' . self::KEY_INPUT . '"'
            . ' value="" autocomplete="off" spellcheck="false"'
            . ' style="width:100%;padding:6px;box-sizing:border-box"'
            . ' placeholder="' . $this->escape($this->label($labels, 'fi_lic_key_placeholder', 'XXXXX-XXXXX-XXXXX-XXXXX')) . '">';

        $html .= '<div style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap">';
        $html .= $this->button('activate', $this->label($labels, 'fi_lic_btn_activate', 'Verify and Activate Licence'));
        $html .= $this->button('refresh', $this->label($labels, 'fi_lic_btn_refresh', 'Update Licence'));
        $html .= $this->button(
            'remove',
            $this->label($labels, 'fi_lic_btn_remove', 'Remove Licence'),
            $this->label($labels, 'fi_lic_confirm_remove', 'Remove the licence from this installation? File Inspector will lock its features until a new licence is activated.'),
        );
        $html .= '</div>';

        return $html . '</div></div>';
    }

    /**
     * @param array<string, mixed> $labels
     */
    private function statusBlock(EditionState $state, array $labels): string
    {
        $tone = 'var(--red)';

        if ($state->valid) {
            $tone = $state->expiredFallback ? 'var(--orange)' : 'var(--green)';
        }

        $html = $this->headline($tone, $this->stateLabel($state, $labels));

        if ($state->valid) {
            $html .= $this->factLine($state, $labels);
        }

        // Where the licence went. The vendor signs the remaining host set into the withdrawal for
        // exactly this reason: the administrator looking at this screen is usually the person who
        // moved it, and the answer is otherwise only visible at v-t.one.
        if (EditionState::WITHDRAWN === $state->reason && [] !== $state->boundDomains) {
            $html .= '<div class="tl_gray" style="font-size:12px;line-height:1.7">' . $this->escape(
                $this->label($labels, 'fi_lic_moved_to', 'Now authorised for') . ': ' . implode(', ', $state->boundDomains),
            ) . '</div>';
        }

        if ([] === $this->hosts->configured()) {
            $html .= $this->headline('var(--red)', $this->label(
                $labels,
                'fi_lic_no_domain',
                'No domain is configured on any root page, so no licence can be activated. Set the domain on the root page first.',
            ));
        }

        return $html;
    }

    /**
     * The facts about an active licence as one quiet dot-separated line, the way the other V&T
     * sections show them: masked key, package and the two dates that matter here.
     *
     * @param array<string, mixed> $labels
     */
    private function factLine(EditionState $state, array $labels): string
    {
        $parts = [
            $this->label($labels, 'fi_lic_key_stored', 'Key') . ': ' . $this->maskedKey(),
            $this->label($labels, 'fi_lic_package', 'Package') . ': ' . $this->packageLabel($state, $labels),
            $this->label($labels, 'fi_lic_from', 'Valid from') . ': ' . $this->from($state),
            $this->label($labels, 'fi_lic_expires', 'Valid until') . ': ' . $this->expiry($state, $labels),
            $this->label($labels, 'fi_lic_verified', 'Last verified') . ': ' . $this->verifiedAt($labels),
        ];

        return '<div class="tl_gray" style="font-size:12px;line-height:1.7">' . $this->escape(implode(' · ', $parts)) . '</div>';
    }

    /**
     * The package as one of exactly three words: Free, Pro or Demo.
     *
     * Display only — it answers "what did this customer buy", never "what may this installation do",
     * which stays with {@see EditionState::isPaid()} and the entitlement boundaries alone. The
     * signed demo marker wins, because a demo is a time-limited Pro and arrives on the paid package
     * code: the package string on its own cannot tell the two apart. Nothing else may stand in for
     * it — not the term, not `lifetime`, not a near expiry. The term is not the package, and the
     * "valid until" row already states it.
     *
     * The one thing below the demo marker that does move the label is the signed Free fallback: a
     * lapsed Pro whose paid capabilities are locked is running as Free, so Free is what it says.
     *
     * Translated strings are rendered as written, never uppercased: that mangles non-ASCII locales
     * and shouts in German.
     *
     * @param array<string, mixed> $labels
     */
    private function packageLabel(EditionState $state, array $labels): string
    {
        if ($state->isDemo || 'demo' === $state->package) {
            return $this->label($labels, 'fi_lic_pkg_demo', 'Demo');
        }

        // Anything that is not the paid code reads as Free, including a package this build has never
        // heard of: claiming less than the record says is the safe direction to be wrong in.
        return 'pro' === $state->package && !$state->expiredFallback
            ? $this->label($labels, 'fi_lic_pkg_pro', 'Pro')
            : $this->label($labels, 'fi_lic_pkg_free', 'Free');
    }

    /** A `div` rather than a `p`, so the backend's own paragraph spacing cannot push it around. */
    private function headline(string $colour, string $text): string
    {
        return sprintf(
            '<div style="font-size:15px;font-weight:bold;color:%s;margin-bottom:4px">%s</div>',
            $colour,
            $this->escape($text),
        );
    }

    /**
     * Handles the section's buttons after Contao has saved the settings form.
     *
     * Contao validates the request token for the backend route before this runs; it is checked again
     * here so the operation itself, and not only the page it sits on, is protected.
     */
    #[AsCallback(table: 'tl_settings', target: 'config.onsubmit', priority: -100)]
    public function handle(DataContainer $dc): void
    {
        $operation = (string) Input::post(self::OPERATION);

        if ('' === $operation) {
            return;
        }

        if (!$this->security->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedException('Managing the ' . EditionProfile::PROJECT . ' edition requires an administrator account.');
        }

        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken($this->csrfTokenName, (string) Input::post('REQUEST_TOKEN')))) {
            throw new AccessDeniedException('Invalid request token.');
        }

        $labels = $GLOBALS['TL_LANG']['tl_settings'] ?? [];
        $key    = (string) Input::postRaw(self::KEY_INPUT);

        if ('remove' === $operation) {
            $this->registrar->remove();
            Message::addInfo($this->label($labels, 'fi_lic_msg_removed', 'Licence removed from this installation.'));
            Controller::reload();

            return;
        }

        $result = 'refresh' === $operation
            ? $this->registrar->refresh($key)
            : $this->registrar->activate($key);

        $this->announce($result, $labels);

        Controller::reload();
    }

    /**
     * @param array{status: string, tier: string} $result
     * @param array<string, mixed>                $labels
     */
    private function announce(array $result, array $labels): void
    {
        switch ($result['status']) {
            case EditionRegistrar::OK:
                Message::addConfirmation('paid' === $result['tier']
                    ? $this->label($labels, 'fi_lic_msg_paid', 'Pro licence active. All features are unlocked.')
                    : $this->label($labels, 'fi_lic_msg_free', 'Free licence active. Upgrade to Pro for the full feature set.'));
                break;

            case EditionRegistrar::NO_KEY:
                Message::addInfo($this->label($labels, 'fi_lic_msg_no_key', 'Enter your licence key to activate this package.'));
                break;

            case EditionRegistrar::NO_DOMAIN:
                Message::addError($this->label($labels, 'fi_lic_msg_no_domain', 'No domain is configured for this installation. Set the domain on your root page in the site structure, then try again.'));
                break;

            case EditionRegistrar::NO_ANCHORS:
                Message::addError($this->label($labels, 'fi_lic_msg_no_anchors', 'This build cannot verify licences. Please reinstall the package from an official release.'));
                break;

            case EditionRegistrar::UNAVAILABLE:
                Message::addError($this->label($labels, 'fi_lic_msg_unavailable', 'The licence service could not be reached. Your installed licence stays active.'));
                break;

            case EditionRegistrar::REJECTED:
                Message::addError($this->label($labels, 'fi_lic_msg_rejected', 'The licence package could not be verified for this installation and was discarded. Your installed licence is unchanged.'));
                break;

            case EditionRegistrar::STORE_FAILED:
                Message::addError($this->label($labels, 'fi_lic_msg_store_failed', 'The licence was verified but could not be saved. Check that var/file_inspector/ is writable.'));
                break;

            default:
                Message::addError($this->label($labels, 'fi_lic_msg_denied', 'This licence key was refused. Check the key and the domains it is bound to at v-t.one.'));
        }
    }

    /**
     * @param array<string, mixed> $labels
     */
    private function stateLabel(EditionState $state, array $labels): string
    {
        if ($state->valid) {
            if ($state->expiredFallback) {
                return $this->label($labels, 'fi_lic_state_expired_fallback', 'Pro licence expired — Free features active');
            }

            return $state->isPaid()
                ? $this->label($labels, 'fi_lic_state_paid', 'Pro licence active')
                : $this->label($labels, 'fi_lic_state_free', 'Free licence active');
        }

        return match ($state->reason) {
            EditionState::MISSING             => $this->label($labels, 'fi_lic_state_none', 'No active licence'),
            EditionState::REFRESH_REQUIRED    => $this->label($labels, 'fi_lic_state_refresh', 'Update required — choose "Update Licence"'),
            EditionState::EXPIRED             => $this->label($labels, 'fi_lic_state_expired', 'Licence expired'),
            // Both mean the same thing to an administrator: the vendor has taken the licence off this
            // installation. They differ only in whether the notice itself could be re-read here.
            EditionState::WITHDRAWN,
            EditionState::SUPERSEDED          => $this->label($labels, 'fi_lic_state_withdrawn', 'Licence withdrawn from this installation'),
            EditionState::LEASE_EXPIRED       => $this->label($labels, 'fi_lic_state_lease', 'Licence must be re-checked — choose "Update Licence"'),
            EditionState::DOMAIN_MISMATCH     => $this->label($labels, 'fi_lic_state_domain', 'Licence is not bound to a domain configured here'),
            EditionState::NO_CONFIGURED_DOMAIN => $this->label($labels, 'fi_lic_state_no_domain', 'No domain is configured for this installation'),
            EditionState::NO_ANCHORS          => $this->label($labels, 'fi_lic_state_no_anchors', 'This build cannot verify licences'),
            default                           => $this->label($labels, 'fi_lic_state_invalid', 'No valid licence'),
        };
    }

    /** Recognisable, not reusable: everything but the last four characters is replaced. */
    private function maskedKey(): string
    {
        $key = $this->resolver->authenticatedKey();

        if ('' === $key) {
            return '–';
        }

        $tail = substr($key, -4);

        return str_repeat('•', max(4, \strlen($key) - 4)) . $tail;
    }

    private function from(EditionState $state): string
    {
        return $state->valid && null !== $state->startsAt ? date('Y-m-d', $state->startsAt) : '–';
    }

    /**
     * @param array<string, mixed> $labels
     */
    private function expiry(EditionState $state, array $labels): string
    {
        if (!$state->valid) {
            return '–';
        }

        if (null === $state->expiresAt) {
            return $this->label($labels, 'fi_lic_lifetime', 'unlimited');
        }

        return date('Y-m-d', $state->expiresAt);
    }

    /**
     * @param array<string, mixed> $labels
     */
    private function verifiedAt(array $labels): string
    {
        $verifiedAt = $this->notes->verifiedAt();

        return 0 === $verifiedAt ? $this->label($labels, 'fi_lic_never', 'never') : date('Y-m-d H:i', $verifiedAt);
    }

    /**
     * `$confirm`, when given, gates the click behind a plain `confirm()` — a courtesy only, the way
     * Contao's own delete buttons work: it does not change what the click submits to.
     */
    private function button(string $operation, string $label, ?string $confirm = null): string
    {
        $extra = null !== $confirm
            ? ' onclick="' . $this->escape('return confirm(' . json_encode($confirm, JSON_THROW_ON_ERROR) . ');') . '"'
            : '';

        return sprintf(
            '<button type="submit" name="%s" value="%s" class="tl_submit"%s>%s</button>',
            self::OPERATION,
            $this->escape($operation),
            $extra,
            $this->escape($label),
        );
    }

    /**
     * @param array<string, mixed> $labels
     */
    private function label(array $labels, string $key, string $fallback): string
    {
        $value = $labels[$key] ?? '';

        return \is_string($value) && '' !== $value ? $value : $fallback;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
