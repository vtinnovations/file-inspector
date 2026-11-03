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

namespace Vtinnovations\FileInspector\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use Vtinnovations\FileInspector\Dto\EditionState;
use Vtinnovations\FileInspector\Repository\EditionRecordStore;
use Vtinnovations\FileInspector\Service\CanonicalForm;
use Vtinnovations\FileInspector\Service\EditionResolver;
use Vtinnovations\FileInspector\Service\HostInventory;
use Vtinnovations\FileInspector\Service\ReleaseAnchors;
use Vtinnovations\FileInspector\Tests\Support\RecordFactory;

/**
 * The offline judgement: signature first, then schema, product, exact-host set and term.
 */
final class EditionResolverTest extends TestCase
{
    private RecordFactory $factory;
    private string $projectDir;

    protected function setUp(): void
    {
        $this->factory    = new RecordFactory();
        $this->projectDir = sys_get_temp_dir() . '/fi-resolver-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->projectDir);
    }

    // ── Authenticity ─────────────────────────────────────────────────────────

    public function testAValidRecordGrantsThePackage(): void
    {
        $state = $this->resolver()->evaluate($this->factory->record());

        self::assertTrue($state->valid);
        self::assertSame('pro', $state->package);
        self::assertTrue($state->isPaid());
        self::assertSame(7, $state->version);
        self::assertSame('example.com', $state->matchedDomain);
        self::assertSame(['example.com', 'staging.example.com'], $state->boundDomains);
        self::assertSame(3, $state->maxDomains);
    }

    public function testASingleEditedByteInvalidatesTheRecord(): void
    {
        $record = $this->factory->record();
        $edited = str_replace('"license_package":"pro"', '"license_package":"max"', $record);

        self::assertNotSame($record, $edited);
        self::assertSame(EditionState::BAD_SIGNATURE, $this->resolver()->evaluate($edited)->reason);
    }

    public function testAddingWhitespaceDoesNotBreakAnHonestRecord(): void
    {
        // The signature covers the canonical form, not the file's formatting: re-indenting a record
        // is not tampering, and must not read as it.
        $payload = json_decode($this->factory->record(), true);
        $pretty  = (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        self::assertTrue($this->resolver()->evaluate($pretty)->valid);
    }

    public function testARecordSignedByAnotherKeyIsRefused(): void
    {
        $foreign = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());

        self::assertSame(
            EditionState::BAD_SIGNATURE,
            $this->resolver()->evaluate($this->factory->record([], $foreign))->reason,
        );
    }

    public function testAnEmptyAnchorSetRefusesEverything(): void
    {
        $resolver = $this->resolver(anchors: new ReleaseAnchors([]));

        self::assertSame(EditionState::NO_ANCHORS, $resolver->evaluate($this->factory->record())->reason);
    }

    public function testAnEnvelopePurposeKeyCannotAuthenticateARecord(): void
    {
        $resolver = $this->resolver(anchors: $this->factory->anchors(['envelope']));

        self::assertSame(EditionState::BAD_SIGNATURE, $resolver->evaluate($this->factory->record())->reason);
    }

    // ── Identity and schema ──────────────────────────────────────────────────

    public function testARecordForAnotherProductIsRefused(): void
    {
        self::assertSame(
            EditionState::WRONG_PRODUCT,
            $this->resolver()->evaluate($this->factory->record(['project_slug' => 'brickie']))->reason,
        );
    }

    public function testAnUnknownSchemaIsRefusedRatherThanGuessed(): void
    {
        self::assertSame(
            EditionState::MALFORMED,
            $this->resolver()->evaluate($this->factory->record(['schema_version' => 3]))->reason,
        );
    }

    public function testAStatusThisBuildDoesNotKnowIsRefusedRatherThanGuessed(): void
    {
        // The contract defines two states, and only two. Anything else may mean something this
        // build has never heard of, so it is refused rather than read as the nearest thing.
        // `revoked` is the other known state and has its own section below.
        self::assertSame(
            EditionState::MALFORMED,
            $this->resolver()->evaluate($this->factory->record(['validation_status' => 'suspended']))->reason,
        );
    }

    public function testARevocationNamingAStillAuthorisedHostIsRefused(): void
    {
        // Authentic, and self-contradictory: it withdraws a host its own authorised set still lists.
        // The vendor refuses to sign this; this side refuses to apply it.
        self::assertSame(
            EditionState::MALFORMED,
            $this->resolver()->evaluate($this->factory->record(['validation_status' => 'revoked']))->reason,
        );
    }

    // ── Exact-host set ───────────────────────────────────────────────────────

    public function testMultipleConfiguredDomainsSucceedWhenAnyOneMatches(): void
    {
        $resolver = $this->resolver(configured: ['other.example.net', 'staging.example.com']);
        $state    = $resolver->evaluate($this->factory->record());

        self::assertTrue($state->valid);
        self::assertSame('staging.example.com', $state->matchedDomain);
    }

    public function testApexWwwSiblingAndNestedHostsAreAllDistinct(): void
    {
        foreach (['www.example.com', 'other.example.com', 'deep.staging.example.com', 'notexample.com'] as $host) {
            $state = $this->resolver(configured: [$host])->evaluate($this->factory->record());

            self::assertSame(EditionState::DOMAIN_MISMATCH, $state->reason, $host . ' must not satisfy the record.');
        }
    }

    public function testARecordCopiedToAnotherInstallationFails(): void
    {
        $resolver = $this->resolver(configured: ['someone-else.example.net'], requestHost: 'someone-else.example.net');

        self::assertSame(EditionState::DOMAIN_MISMATCH, $resolver->evaluate($this->factory->record())->reason);
    }

    public function testAnInstallationWithoutAConfiguredDomainCannotBeJudged(): void
    {
        $resolver = $this->resolver(configured: []);
        $state    = $resolver->evaluate($this->factory->record());

        self::assertSame(EditionState::NO_CONFIGURED_DOMAIN, $state->reason);
        // Still authentic, so its version is carried through as a rollback floor.
        self::assertSame(7, $state->version);
    }

    public function testTheOperationDomainMustBelongToTheSignedSet(): void
    {
        self::assertSame(
            EditionState::MALFORMED,
            $this->resolver()->evaluate($this->factory->record(['license_domain' => 'other.example.com']))->reason,
        );
    }

    public function testTheRequestDomainMustEqualTheSignedOperationDomain(): void
    {
        $resolver = $this->resolver(configured: ['example.com', 'staging.example.com']);

        self::assertTrue($resolver->evaluate($this->factory->record(), 'example.com')->valid);
        self::assertSame(
            EditionState::DOMAIN_MISMATCH,
            $resolver->evaluate($this->factory->record(), 'staging.example.com')->reason,
        );
    }

    public function testUnsortedDuplicateWildcardAndMalformedSetsAreRefused(): void
    {
        $sets = [
            ['staging.example.com', 'example.com'],                 // not sorted
            ['example.com', 'example.com'],                         // duplicate
            ['example.com', '*.example.com'],                       // wildcard
            ['example.com', 'EXAMPLE.NET'],                         // not normalised
            ['example.com', 'trailing.example.com.'],               // not normalised
            [],                                                     // empty
        ];

        foreach ($sets as $set) {
            $state = $this->resolver()->evaluate($this->factory->record(['license_domains' => $set]));

            self::assertSame(EditionState::MALFORMED, $state->reason, json_encode($set));
        }
    }

    public function testNineThousandNineHundredNinetyNineIsNotAWildcard(): void
    {
        $record = $this->factory->record(['license_max_domains' => 9999]);

        self::assertTrue($this->resolver()->evaluate($record)->valid);
        self::assertSame(
            EditionState::DOMAIN_MISMATCH,
            $this->resolver(configured: ['unlisted.example.com'])->evaluate($record)->reason,
        );
    }

    public function testMoreBoundDomainsThanTheAllowanceStaysValid(): void
    {
        // Lowering an allowance must not take an already bound installation dark.
        $record = $this->factory->record(['license_max_domains' => 1]);

        self::assertTrue($this->resolver()->evaluate($record)->valid);
    }

    public function testANonPositiveAllowanceIsRefused(): void
    {
        foreach ([0, -1, '3'] as $allowance) {
            self::assertSame(
                EditionState::MALFORMED,
                $this->resolver()->evaluate($this->factory->record(['license_max_domains' => $allowance]))->reason,
            );
        }
    }

    public function testALegacyRecordWithoutTheHostSetRequiresARefresh(): void
    {
        $record = $this->factory->record(['license_domains' => null, 'license_max_domains' => null]);
        $state  = $this->resolver()->evaluate($record);

        self::assertSame(EditionState::REFRESH_REQUIRED, $state->reason);
        self::assertSame(7, $state->version, 'It stays usable as rollback material.');
        self::assertSame([], $state->boundDomains, 'Nothing is invented locally.');
    }

    // ── Term ─────────────────────────────────────────────────────────────────

    public function testAnExpiredRecordIsRefused(): void
    {
        self::assertSame(
            EditionState::EXPIRED,
            $this->resolver()->evaluate($this->factory->record([
                'license_expires_at' => time() - 60,
                'free_available'     => false,
            ]))->reason,
        );
    }

    public function testAnExpiredProRecordWithSignedFreeAvailableFallsBackToFree(): void
    {
        $state = $this->resolver()->evaluate($this->factory->record([
            'license_expires_at' => time() - 60,
            'free_available'     => true,
        ]));

        self::assertTrue($state->valid);
        self::assertTrue($state->expiredFallback);
        self::assertTrue($state->isFree());
        self::assertSame('pro', $state->package, 'The original package is kept for display.');
        self::assertSame(EditionState::OK, $state->reason);
        // Still tied to the same signed key, domains and scope — nothing is invented.
        self::assertSame('example.com', $state->matchedDomain);
        self::assertSame(['example.com', 'staging.example.com'], $state->boundDomains);
    }

    public function testAnExpiredFreeRecordHasNoFurtherFallback(): void
    {
        // free_available describes a paid record's downgrade path; a Free/Trial package that itself
        // expires has nothing beneath it to fall back to.
        self::assertSame(
            EditionState::EXPIRED,
            $this->resolver()->evaluate($this->factory->record([
                'license_package'    => 'free',
                'license_expires_at' => time() - 60,
                'free_available'     => true,
            ]))->reason,
        );
    }

    public function testARecordThatHasNotStartedIsRefused(): void
    {
        self::assertSame(
            EditionState::NOT_STARTED,
            $this->resolver()->evaluate($this->factory->record(['license_starts_at' => time() + 3600]))->reason,
        );
    }

    public function testAMissingExpiryCountsAsPerpetualOnlyWhenTheRecordSaysSo(): void
    {
        $lifetime = $this->factory->record(['license_expires_at' => null, 'license_lifetime' => true]);
        $stripped = $this->factory->record(['license_expires_at' => null]);

        self::assertTrue($this->resolver()->evaluate($lifetime)->valid);
        self::assertNull($this->resolver()->evaluate($lifetime)->expiresAt);
        self::assertSame(EditionState::MALFORMED, $this->resolver()->evaluate($stripped)->reason);
    }

    // ── Stored state ─────────────────────────────────────────────────────────

    public function testNothingStoredIsMissingRatherThanInvalid(): void
    {
        self::assertSame(EditionState::MISSING, $this->resolver()->state()->reason);
        self::assertSame('', $this->resolver()->authenticatedKey());
        self::assertSame(0, $this->resolver()->authenticatedVersion());
    }

    public function testTheKeyIsReadOnlyFromAnAuthenticRecordEvenWhenEntitlementIsWithheld(): void
    {
        // Bound elsewhere, so nothing is granted — but the record is authentic and the vendor still
        // needs to hear from this installation.
        $store    = new EditionRecordStore($this->projectDir);
        $resolver = $this->resolver(configured: ['elsewhere.example.net'], store: $store);

        $store->replace($this->factory->record(), null, static fn (): bool => true);

        self::assertFalse($resolver->state()->valid);
        self::assertSame('FI-TEST-0000-1234', $resolver->authenticatedKey());
        self::assertSame(7, $resolver->authenticatedVersion());
    }

    public function testATamperedStoredRecordYieldsNoKeyAtAll(): void
    {
        $store    = new EditionRecordStore($this->projectDir);
        $resolver = $this->resolver(store: $store);

        $store->replace(str_replace('"pro"', '"max"', $this->factory->record()), null, static fn (): bool => true);

        self::assertSame('', $resolver->authenticatedKey());
        self::assertSame(0, $resolver->authenticatedVersion());
    }

    // ── Withdrawal: the authentic negative state ─────────────────────────────

    public function testASignedWithdrawalIsAnAuthoritativeStateAndNotAFailedCheck(): void
    {
        $state = $this->resolver()->evaluate($this->factory->withdrawal());

        self::assertFalse($state->valid, 'Nothing may be granted by a withdrawal.');
        self::assertSame(EditionState::WITHDRAWN, $state->reason);
        self::assertSame(8, $state->version);
        self::assertSame('example.com', $state->matchedDomain, 'The host being withdrawn.');
        self::assertSame(['new.example.net'], $state->boundDomains, 'Where the licence went.');
    }

    public function testAWithdrawalMayCarryAnEmptyAuthorisedSet(): void
    {
        // Releasing the last domain leaves nothing behind. An issued record may never say this; a
        // withdrawal saying it is the truth, and refusing it would leave the host licensed for ever.
        $state = $this->resolver()->evaluate($this->factory->withdrawal(['license_domains' => []]));

        self::assertSame(EditionState::WITHDRAWN, $state->reason);
        self::assertSame([], $state->boundDomains);
    }

    public function testAWithdrawalThatStillListsItsOwnTargetIsRefused(): void
    {
        // The vendor refuses to sign this, and so does this side: a withdrawal naming a host the
        // licence still authorises would be an outage nobody asked for.
        $state = $this->resolver()->evaluate($this->factory->withdrawal([
            'license_domains' => ['example.com', 'new.example.net'],
        ]));

        self::assertSame(EditionState::MALFORMED, $state->reason);
    }

    public function testAWithdrawalDeliveredUnderAnotherHostIsRefused(): void
    {
        self::assertSame(
            EditionState::DOMAIN_MISMATCH,
            $this->resolver()->evaluate($this->factory->withdrawal(), 'staging.example.com')->reason,
        );
    }

    public function testAWithdrawalMustNameAHostThisInstallationAnswersFor(): void
    {
        // How the vendor discovers which of `example.com` / `www.example.com` an installation
        // actually serves: the one it does not serve says no.
        $withdrawal = $this->factory->withdrawal(['license_domain' => 'www.example.com']);

        self::assertSame(
            EditionState::DOMAIN_MISMATCH,
            $this->resolver()->evaluate($withdrawal, 'www.example.com')->reason,
        );
    }

    public function testALifetimeRecordCanStillBeWithdrawn(): void
    {
        // "Lifetime" means no expiry. It does not mean irrevocable.
        $withdrawal = $this->factory->withdrawal([
            'license_lifetime'   => true,
            'license_expires_at' => null,
        ]);

        self::assertSame(EditionState::WITHDRAWN, $this->resolver()->evaluate($withdrawal)->reason);
    }

    // ── Withdrawal as the floor: rollback resistance ─────────────────────────

    public function testAStoredWithdrawalOutranksTheRecordItWithdraws(): void
    {
        $store    = new EditionRecordStore($this->projectDir);
        $resolver = $this->resolver(store: $store);

        $store->replace($this->factory->record(), null, static fn (): bool => true);
        $store->writeWithdrawal('FI-TEST-0000-1234', $this->factory->withdrawal());

        $state = $resolver->state();

        self::assertFalse($state->valid);
        self::assertSame(EditionState::WITHDRAWN, $state->reason, 'Reported as what the notice says, not as a corrupt record.');
        self::assertSame(['new.example.net'], $state->boundDomains);
    }

    public function testRestoringAnOlderValidRecordCannotUndoAWithdrawal(): void
    {
        $store    = new EditionRecordStore($this->projectDir);
        $resolver = $this->resolver(store: $store);

        $store->writeWithdrawal('FI-TEST-0000-1234', $this->factory->withdrawal());

        // A backup from before the transfer: genuinely signed, genuinely valid, simply out of date.
        $store->replace($this->factory->record(['license_version' => 7]), null, static fn (): bool => true);

        self::assertFalse($resolver->state()->valid);
        self::assertSame(8, $resolver->withdrawalVersion('FI-TEST-0000-1234'));
    }

    public function testAWithdrawalAtTheSameRevisionAlsoOutranksTheRecord(): void
    {
        $store    = new EditionRecordStore($this->projectDir);
        $resolver = $this->resolver(store: $store);

        $store->replace($this->factory->record(['license_version' => 7]), null, static fn (): bool => true);
        $store->writeWithdrawal('FI-TEST-0000-1234', $this->factory->withdrawal(['license_version' => 7]));

        self::assertFalse($resolver->state()->valid);
    }

    public function testANewerValidRecordOutranksAnEarlierWithdrawal(): void
    {
        $store    = new EditionRecordStore($this->projectDir);
        $resolver = $this->resolver(store: $store);

        $store->writeWithdrawal('FI-TEST-0000-1234', $this->factory->withdrawal(['license_version' => 8]));
        $store->replace($this->factory->record(['license_version' => 9]), null, static fn (): bool => true);

        // The licence came back — bound again, at a revision the vendor issued after withdrawing it.
        self::assertTrue($resolver->state()->valid);
    }

    public function testAWithdrawalOfAnotherLicenceLeavesThisOneAlone(): void
    {
        $store    = new EditionRecordStore($this->projectDir);
        $resolver = $this->resolver(store: $store);

        $store->replace($this->factory->record(), null, static fn (): bool => true);
        $store->writeWithdrawal('SOMEONE-ELSES-KEY', $this->factory->withdrawal([
            'license_key'     => 'SOMEONE-ELSES-KEY',
            'license_version' => 99,
        ]));

        self::assertTrue($resolver->state()->valid, 'A host that changed hands must not disable the new owner.');
    }

    public function testAWithdrawalNoticeNamingAnotherLicenceIsIgnored(): void
    {
        $store    = new EditionRecordStore($this->projectDir);
        $resolver = $this->resolver(store: $store);

        $store->replace($this->factory->record(), null, static fn (): bool => true);

        // Filed under this licence, but the signed contents are about another one. Believing the
        // filename over the signature is how a floor would be raised by moving a file.
        $store->writeWithdrawal('FI-TEST-0000-1234', $this->factory->withdrawal([
            'license_key'     => 'SOMEONE-ELSES-KEY',
            'license_version' => 99,
        ]));

        self::assertTrue($resolver->state()->valid);
        self::assertSame(0, $resolver->withdrawalVersion('FI-TEST-0000-1234'));
    }

    public function testATamperedWithdrawalNoticeCannotWithholdAnything(): void
    {
        $store    = new EditionRecordStore($this->projectDir);
        $resolver = $this->resolver(store: $store);

        $store->replace($this->factory->record(), null, static fn (): bool => true);
        $store->writeWithdrawal(
            'FI-TEST-0000-1234',
            str_replace('"license_version":8', '"license_version":99', $this->factory->withdrawal()),
        );

        self::assertTrue($resolver->state()->valid);
        self::assertSame(0, $resolver->withdrawalVersion('FI-TEST-0000-1234'));
    }

    // ── The signed refresh lease ─────────────────────────────────────────────

    public function testARecordPastItsSignedGracePeriodStopsGranting(): void
    {
        $state = $this->resolver()->evaluate($this->factory->record([
            'license_refresh_required_at' => time() - 172800,
            'license_grace_until'         => time() - 60,
        ]));

        self::assertFalse($state->valid, 'A lease that has run out must fail closed, not run on.');
        self::assertSame(EditionState::LEASE_EXPIRED, $state->reason);
        self::assertSame(7, $state->version, 'Still authentic, so it still counts as rollback material.');
    }

    public function testARecordInsideItsSignedGracePeriodStillGrants(): void
    {
        $state = $this->resolver()->evaluate($this->factory->record([
            'license_refresh_required_at' => time() - 60,
            'license_grace_until'         => time() + 86400,
        ]));

        self::assertTrue($state->valid, 'A vendor outage inside the signed grace period is not a licence problem.');
    }

    public function testALeaseFieldThatCannotBeReadFailsClosed(): void
    {
        self::assertSame(
            EditionState::MALFORMED,
            $this->resolver()->evaluate($this->factory->record(['license_grace_until' => 'soon']))->reason,
        );
    }

    public function testTheRefreshDeadlineIsTakenFromInsideTheSignature(): void
    {
        $store    = new EditionRecordStore($this->projectDir);
        $resolver = $this->resolver(store: $store);

        self::assertNull($resolver->refreshDueAt(), 'Nothing stored, so there is nothing to ask about.');

        $store->replace($this->factory->record(['license_verified_at' => 1_784_880_547]), null, static fn (): bool => true);
        $resolver->reset();

        self::assertSame(1_784_880_547 + 86400, $resolver->refreshDueAt());
    }

    public function testASignedRefreshDeadlineOverridesTheOrdinaryInterval(): void
    {
        $store    = new EditionRecordStore($this->projectDir);
        $resolver = $this->resolver(store: $store);

        $store->replace(
            $this->factory->record(['license_refresh_required_at' => 1_800_000_000]),
            null,
            static fn (): bool => true,
        );

        self::assertSame(1_800_000_000, $resolver->refreshDueAt());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * @param list<string> $configured
     */
    private function resolver(
        array $configured = ['example.com'],
        string $requestHost = 'example.com',
        ?ReleaseAnchors $anchors = null,
        ?EditionRecordStore $store = null,
    ): EditionResolver {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn($configured);

        $stack = new RequestStack();
        $stack->push(Request::create('https://' . $requestHost . '/contao'));

        $router = $this->createMock(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext(host: 'localhost'));

        return new EditionResolver(
            $store ?? new EditionRecordStore($this->projectDir),
            new CanonicalForm(),
            $anchors ?? $this->factory->anchors(),
            new HostInventory($connection, $stack, $router),
        );
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}
