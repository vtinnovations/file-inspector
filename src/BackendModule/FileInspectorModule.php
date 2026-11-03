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

namespace Vtinnovations\FileInspector\BackendModule;

use Contao\BackendModule;
use Contao\BackendTemplate;
use Contao\BackendUser;
use Contao\Controller;
use Contao\Input;
use Contao\Message;
use Contao\System;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Csrf\CsrfToken;
use Vtinnovations\FileInspector\DeepScan\SourceFileIterator;
use Vtinnovations\FileInspector\Dto\ConvertibleImage;
use Vtinnovations\FileInspector\Dto\MinifiableFile;
use Vtinnovations\FileInspector\Dto\ReferenceEvidence;
use Vtinnovations\FileInspector\Dto\ScanMetadata;
use Vtinnovations\FileInspector\Dto\ScanResult;
use Vtinnovations\FileInspector\Dto\UncertaintyReason;
use Vtinnovations\FileInspector\Enum\ScanMode;
use Vtinnovations\FileInspector\Job\DeleteJob;
use Vtinnovations\FileInspector\Job\DeleteJobRunner;
use Vtinnovations\FileInspector\Job\DeleteJobStore;
use Vtinnovations\FileInspector\Job\RestoreJob;
use Vtinnovations\FileInspector\Job\RestoreJobRunner;
use Vtinnovations\FileInspector\Job\RestoreJobStore;
use Vtinnovations\FileInspector\Job\ScanJob;
use Vtinnovations\FileInspector\Job\ScanJobRunner;
use Vtinnovations\FileInspector\Job\ScanJobStore;
use Vtinnovations\FileInspector\Repository\ScanRepository;
use Vtinnovations\FileInspector\Service\BinStore;
use Vtinnovations\FileInspector\Service\ExportStore;
use Vtinnovations\FileInspector\Service\CleanupService;
use Vtinnovations\FileInspector\Service\EditionRegistrar;
use Vtinnovations\FileInspector\Service\EntitlementDeniedException;
use Vtinnovations\FileInspector\Service\EntitlementPolicy;
use Vtinnovations\FileInspector\Service\FileUsageExplorer;
use Vtinnovations\FileInspector\Service\IgnoreRules;
use Vtinnovations\FileInspector\Service\ImageOptimizationService;
use Vtinnovations\FileInspector\Service\InUseGuard;
use Vtinnovations\FileInspector\Service\MinifyBackupStore;
use Vtinnovations\FileInspector\Service\MinifyService;
use Vtinnovations\FileInspector\Service\SessionEntryNotice;
use Vtinnovations\FileInspector\Service\UsageSignal;
use Vtinnovations\FileInspector\Service\RetentionStore;
use Vtinnovations\FileInspector\Service\ScanRetentionManager;
use Vtinnovations\FileInspector\Service\SettingsStore;
use Vtinnovations\FileInspector\Service\UnusedFileScanner;

/**
 * Backend module rendered under System > File Inspector.
 *
 * HTTP surface:
 *
 *   GET  (no param)              — landing page with mode selector (Normal / Deep).
 *   GET  ?scan=run               — run Normal scan.
 *   GET  ?scan=run&mode=deep     — run Deep scan.
 *   GET  ?view=history           — list saved scan records.
 *   GET  ?view=detail&id=X       — scan details dashboard for a single saved scan.
 *   GET  ?view=scan&id=X         — reload a saved scan report (full results).
 *   GET  ?fi_download=TOKEN     — stream a pending Export & Delete archive (step 2 below).
 *
 *   GET  ?view=bin               — list the recycle bin (recoverable deleted files).
 *
 *   GET  ?view=minify            — list every .css/.js file under the upload directory.
 *   POST fi_action=fi_minify    — validate selection, minify each file in place (backing up the
 *                                  original first), then redirect back to the list.
 *
 *   GET  ?view=images                — list every convertible image file under the upload directory.
 *   POST fi_action=fi_convert_image — validate selection + target format, convert each file to a
 *                                      new sibling file (original untouched; existing targets are
 *                                      skipped, never overwritten), then redirect back to the list.
 *
 *   POST fi_action=fi_zip      — validate selection, create a ZIP export and stream it.
 *   POST fi_action=fi_delete   — validate selection, move files to the bin, purge DBAFS rows, log,
 *                                  then redirect to a fresh scan in the same mode.
 *
 *   Export & Delete (never downloads and deletes in one request):
 *     POST fi_action=fi_export_delete         — create ZIP, persist pending session, show screen.
 *     GET  ?fi_download=TOKEN                   — download the export archive (separate request).
 *     POST fi_action=fi_export_delete_confirm — re-validate + delete, then redirect to results.
 *     POST fi_action=fi_export_cancel         — discard the pending session, redirect to results.
 *
 *   Recycle bin (restore is never entitlement-gated):
 *     POST fi_action=fi_restore      — restore selected entries, or show the conflict screen.
 *     POST fi_action=fi_bin_resolve  — restore after resolving conflicts (replace/skip).
 *     POST fi_action=fi_bin_delete   — permanently remove selected entries from the bin.
 *     POST fi_action=fi_bin_empty    — permanently remove every entry from the bin.
 *
 * All POST branches require a valid Contao CSRF token. Scan results are
 * automatically saved to tl_fi_scan + var/fi_scans/ after every run.
 * ScanRetentionManager runs after each save to enforce the configured retention
 * policy (max count / max age).
 */
class FileInspectorModule extends BackendModule
{
    protected $strTemplate = 'be_file_inspector';

    /** Absolute path to the temp ZIP file to stream, set by handleZip(). */
    private ?string $earlyZipPath = null;

    /** Suggested download filename for the ZIP, set alongside earlyZipPath. */
    private string $earlyZipFilename = '';

    /**
     * Whether to delete the streamed ZIP after sending it. True for one-shot
     * downloads (fi_zip); false for Export & Delete downloads, whose archive
     * must survive until the user confirms or cancels the pending deletion.
     */
    private bool $earlyZipDeleteAfter = true;

    /** URL to redirect the browser to, set by handleDelete() / renderScanError(). */
    private ?string $earlyRedirectUrl = null;

    /**
     * JSON body to emit instead of the normal template output.
     * Set by the four AJAX handler methods (start / tick / cancel / status).
     */
    private ?string $earlyAjaxResponse = null;

    /** HTTP status code to send alongside earlyAjaxResponse (default 200). */
    private int $earlyAjaxStatus = 200;

    /**
     * Per-request cache of table → {column => true} used when resolving the
     * parent chain of referencing records in the Evidence Viewer.
     *
     * @var array<string, array<string, bool>>
     */
    private array $tableColumnCache = [];

    /** Cache for {@see resolveFontBaseUrl()}; computed once per request. */
    private ?string $fontBaseUrl = null;

    /**
     * Override generate() to intercept two cases that must bypass normal template rendering:
     *
     *   earlyZipPath     — stream a ZIP export directly to the browser.
     *   earlyRedirectUrl — send an HTTP redirect (e.g. after file deletion).
     *
     * Both cases clear all active PHP output buffers first so that Contao's template
     * rendering context cannot capture or corrupt the binary/redirect response.
     */
    public function generate(): string
    {
        $this->Template = $this->newTemplate($this->strTemplate);
        $this->compile();

        // ZIP download: flush buffers then stream the archive.
        if (null !== $this->earlyZipPath) {
            $zipPath  = $this->earlyZipPath;
            $filename = $this->earlyZipFilename ?: 'export.zip';

            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . addslashes($filename) . '"');
            header('Content-Length: ' . (string) filesize($zipPath));
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Pragma: no-cache');
            header('Expires: 0');

            readfile($zipPath);

            if ($this->earlyZipDeleteAfter) {
                @unlink($zipPath);
            }

            exit(0);
        }

        // AJAX response: flush buffers, set status code, emit JSON, exit.
        if (null !== $this->earlyAjaxResponse) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            if (200 !== $this->earlyAjaxStatus) {
                http_response_code($this->earlyAjaxStatus);
            }

            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-cache, no-store, must-revalidate');
            header('X-Content-Type-Options: nosniff');

            echo $this->earlyAjaxResponse;
            exit(0);
        }

        // Post-action redirect (e.g. after deletion or scan error): flush buffers then redirect.
        if (null !== $this->earlyRedirectUrl) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            header('Location: ' . $this->earlyRedirectUrl, true, 303);
            exit(0);
        }

        return $this->Template->parse();
    }

    /**
     * The entitlement gates run before dispatching, but the services enforce their own boundaries
     * as well. If one of those refuses — a direct call, a future caller, a path the gates did not
     * classify — it lands here and is reported like any other refusal rather than as a 500.
     */
    protected function compile(): void
    {
        try {
            $this->dispatch();
        } catch (EntitlementDeniedException $e) {
            $this->refuse(
                System::getContainer()->get(EntitlementPolicy::class),
                '' !== (string) Input::get('fi_ajax'),
                $e->paidRequired,
            );
        }
    }

    private function dispatch(): void
    {
        $container = System::getContainer();

        // Load the module's language file up front so flash messages produced
        // by POST handlers (which redirect without rendering a template) are
        // already translated when created.
        System::loadLanguageFile('be_file_inspector');

        $this->armSignals($container);
        $this->refreshInBackground($container);

        /** @var \Symfony\Component\Routing\RouterInterface $router */
        $router = $container->get('router');

        $moduleUrl     = $router->generate('contao_backend', ['do' => 'file_inspector']);
        $scanUrl       = $router->generate('contao_backend', ['do' => 'file_inspector', 'scan' => 'run']);
        $settingsUrl   = $moduleUrl . '&view=settings';
        $usageUrl      = $moduleUrl . '&view=usage';
        $historyUrl    = $moduleUrl . '&view=history';
        $binUrl        = $moduleUrl . '&view=bin';
        $minifyUrl     = $moduleUrl . '&view=minify';
        $imagesUrl     = $moduleUrl . '&view=images';

        $this->applyNav($moduleUrl, 'module');
        $this->Template->scanUrl       = $scanUrl;
        $this->Template->csrfToken     = $this->getCsrfTokenValue();
        $this->Template->scanModes     = ScanMode::cases();

        // ── Request routing inputs ───────────────────────────────────────────
        $action     = $this->isPost() ? (string) ($_POST['fi_action'] ?? '') : '';
        $ajaxAction = (string) Input::get('fi_ajax');
        $view       = (string) Input::get('view');
        $isAjax     = '' !== $ajaxAction;

        // CSRF guards every POST action.
        if ('' !== $action && !$this->isValidRequestToken()) {
            $this->renderError($this->uffLang('msg_invalid_token', 'Invalid or expired request token. Please reload the page and try again.'));
            return;
        }

        // ── Entitlement gates ────────────────────────────────────────────────
        // Nothing renders without a valid record; each protected operation then asks for the
        // capability it actually needs. The services behind them ask again at their own boundary.
        /** @var EntitlementPolicy $policy */
        $policy = $container->get(EntitlementPolicy::class);

        if (!$policy->allowsInspection()) {
            $this->refuse($policy, $isAjax, false);
            return;
        }

        $capability = $this->requiredCapability($action, $ajaxAction, $view);

        if (null !== $capability && !$policy->allows($capability)) {
            $this->refuse($policy, $isAjax, true);
            return;
        }

        // Tier flag for the dashboard: free installations run Normal Scan synchronously
        // (async scanning and Deep Scan are Pro), so the UI must adapt.
        $this->Template->isPro = $policy->allowsDeepScan();

        // ── POST actions ─────────────────────────────────────────────────────
        if ('' !== $action) {
            /** @var CleanupService $cleanup */
            $cleanup = $container->get(CleanupService::class);

            /** @var MinifyService $minify */
            $minify = $container->get(MinifyService::class);

            /** @var ImageOptimizationService $images */
            $images = $container->get(ImageOptimizationService::class);

            switch ($action) {
                case 'fi_minify':
                    $this->handleMinifyAction($minify, $minifyUrl);
                    return;

                case 'fi_convert_image':
                    $this->handleImageConvertAction($images, $imagesUrl);
                    return;

                case 'fi_zip':
                    $this->handleZip($cleanup);
                    return;

                case 'fi_delete':
                    $this->handleDelete($cleanup, $scanUrl);
                    return;

                case 'fi_export_delete':
                    $this->handleExportDelete($container, $cleanup, $moduleUrl, $scanUrl);
                    return;

                case 'fi_export_delete_confirm':
                    $this->handleExportDeleteConfirm($container, $cleanup, $scanUrl);
                    return;

                case 'fi_export_cancel':
                    $this->handleExportCancel($container, $scanUrl);
                    return;

                case 'fi_settings_save':
                    $this->handleSettingsSave($container, $settingsUrl);
                    return;

                case 'fi_settings_reset':
                    $this->handleSettingsReset($container, $settingsUrl);
                    return;

                case 'fi_scan_delete':
                    $this->handleScanDelete($container, $historyUrl);
                    return;

                case 'fi_retention_save':
                    $this->handleRetentionSave($container, $historyUrl);
                    return;

                case 'fi_restore':
                    $this->handleRestore($container, $moduleUrl, $binUrl);
                    return;

                case 'fi_bin_resolve':
                    $this->handleBinResolve($container, $binUrl);
                    return;

                case 'fi_bin_delete':
                    $this->handleBinDelete($container, $binUrl);
                    return;

                case 'fi_bin_empty':
                    $this->handleBinEmpty($container, $binUrl);
                    return;
            }
        }

        // ── AJAX endpoints (async scan progress) ─────────────────────────────
        //   GET  ?fi_ajax=status          — check whether a scan is running
        //   POST ?fi_ajax=start           — create a new job (requires CSRF token)
        //   GET  ?fi_ajax=tick&job=ID     — advance one batch and return progress
        //   POST ?fi_ajax=cancel&job=ID   — abort a running job (requires CSRF token)
        if ('' !== $ajaxAction) {
            $this->handleAjax($container, $ajaxAction);
            return;
        }

        // ── GET: stream a pending Export & Delete archive ─────────────────────
        $downloadToken = (string) Input::get('fi_download');

        if ('' !== $downloadToken) {
            $this->handleExportDownload($container, $downloadToken);
            return;
        }

        // ── GET: ignore-rules settings page ──────────────────────────────────
        if ('settings' === Input::get('view')) {
            $this->handleSettings($container, $moduleUrl, $settingsUrl);
            return;
        }

        // ── GET: File Usage Explorer ──────────────────────────────────────────
        if ('usage' === Input::get('view')) {
            $this->handleUsageExplorer($container, $moduleUrl, $usageUrl, $scanUrl);
            return;
        }

        // ── GET: Minify CSS/JS ──────────────────────────────────────────────────
        if ('minify' === Input::get('view')) {
            $this->handleMinify($container, $moduleUrl, $minifyUrl);
            return;
        }

        // ── GET: Image Optimization ───────────────────────────────────────────
        if ('images' === Input::get('view')) {
            $this->handleImages($container, $moduleUrl, $imagesUrl);
            return;
        }

        // ── GET: history list ─────────────────────────────────────────────────
        if ('history' === Input::get('view')) {
            $this->handleHistory($container, $moduleUrl);
            return;
        }

        // ── GET: recycle bin ──────────────────────────────────────────────────
        if ('bin' === Input::get('view')) {
            $this->handleBin($container, $moduleUrl);
            return;
        }

        // ── GET: scan details dashboard ───────────────────────────────────────
        if ('detail' === Input::get('view') && null !== Input::get('id')) {
            $this->handleDetail($container, $moduleUrl, $scanUrl);
            return;
        }

        // ── GET: reload a saved scan ──────────────────────────────────────────
        if ('scan' === Input::get('view') && null !== Input::get('id')) {
            $this->handleViewScan($container, $moduleUrl, $scanUrl);
            return;
        }

        // ── GET: run scan / landing page ──────────────────────────────────────
        $hasRun = 'run' === Input::get('scan');

        $this->Template->hasRun       = $hasRun;
        $this->Template->report       = null;
        $this->Template->scanMode     = ScanMode::Normal;
        $this->Template->isHistorical = false;

        // Dashboard summary shown on the landing page: last scan + total count.
        $this->Template->dashLastScan  = null;
        $this->Template->dashScanCount = 0;

        if (!$hasRun) {
            try {
                /** @var ScanRepository $repo */
                $repo                          = $container->get(ScanRepository::class);
                $this->Template->dashScanCount = $repo->countAll();
                $latestId                      = $repo->latestId();
                $this->Template->dashLastScan  = null !== $latestId ? $repo->loadRecord($latestId) : null;
            } catch (\Throwable) {
                // Dashboard is best-effort; fall back to the plain landing page.
            }
        }

        if ($hasRun) {
            $mode = ScanMode::tryFrom((string) Input::get('mode')) ?? ScanMode::Normal;

            try {
                /** @var UnusedFileScanner $scanner */
                $scanner = $container->get(UnusedFileScanner::class);
                $report  = $scanner->scan($mode);
            } catch (\Throwable $e) {
                $this->logInternalError($e, 'synchronous scan');
                $this->renderError($this->uffLang('error_scan_failed', 'The scan could not be completed.'));
                return;
            }

            // Auto-save every scan so operators can review history later.
            try {
                /** @var ScanRepository $repo */
                $repo        = $container->get(ScanRepository::class);
                $metadata    = $this->buildMetadata($container, $mode, $report->scannedAt);
                $savedScanId = $repo->save($report, $this->resolveOperatorName(), $metadata);

                // Apply retention policy after saving.
                /** @var ScanRetentionManager $retention */
                $retention = $container->get(ScanRetentionManager::class);
                $retention->cleanup();
            } catch (\Throwable) {
                // Saving history is best-effort; never abort the scan display.
                $savedScanId = null;
            }

            $this->Template->report   = $report;
            $this->Template->scanMode = $mode;
            $this->Template->scanId   = $savedScanId ?? null;
        }
    }

    // ── Entitlement gates ─────────────────────────────────────────────────────

    /**
     * The capability the current request needs, or null when a valid record of any kind is enough.
     *
     * The edition itself is managed in Contao → Settings, so nothing here has to stay reachable for
     * an unlicensed administrator: they are pointed at that section instead.
     */
    private function requiredCapability(string $action, string $ajax, string $view): ?string
    {
        // Cleanup, export, ignore rules and retention all change something.
        // Recycle-bin actions are deliberately ungated: a user must always be able to
        // recover (or clear) their own deleted files, even if the licence has lapsed.
        if ('' !== $action) {
            return match ($action) {
                'fi_settings_save', 'fi_settings_reset'                              => EntitlementPolicy::RULES,
                'fi_scan_delete', 'fi_retention_save'                                => EntitlementPolicy::HISTORY,
                'fi_restore', 'fi_bin_resolve', 'fi_bin_delete', 'fi_bin_empty'    => null,
                'fi_minify'                                                            => EntitlementPolicy::MINIFY,
                'fi_convert_image'                                                     => EntitlementPolicy::IMAGE_OPTIMIZATION,
                default                                                                => EntitlementPolicy::CLEANUP,
            };
        }

        // Async scanning and progress tracking are Pro; the evidence viewer is free.
        // Async delete operations are gated by CLEANUP (same as the synchronous delete path).
        if ('' !== $ajax) {
            if (\in_array($ajax, ['status', 'start', 'tick', 'cancel'], true)) {
                return EntitlementPolicy::BACKGROUND;
            }

            if (\in_array($ajax, ['delete_start', 'delete_tick', 'delete_cancel', 'delete_status'], true)) {
                return EntitlementPolicy::CLEANUP;
            }

            // Restore from bin is deliberately ungated — matches the synchronous restore path.
            if (\in_array($ajax, ['restore_start', 'restore_tick', 'restore_cancel', 'restore_status'], true)) {
                return null;
            }

            return null;
        }

        // Export & Delete archive download is part of the cleanup workflow.
        if ('' !== (string) Input::get('fi_download')) {
            return EntitlementPolicy::CLEANUP;
        }

        if ('settings' === $view) {
            return EntitlementPolicy::RULES;
        }

        if ('minify' === $view) {
            return EntitlementPolicy::MINIFY;
        }

        if ('images' === $view) {
            return EntitlementPolicy::IMAGE_OPTIMIZATION;
        }

        // Deep Scan is Pro; Normal Scan is free.
        if ('run' === Input::get('scan') && 'deep' === (string) Input::get('mode')) {
            return EntitlementPolicy::DEEP_SCAN;
        }

        return null;
    }

    /**
     * One refusal shape: JSON for AJAX callers, an inline notice otherwise. Both are generic and
     * point at the section where the edition is actually managed.
     */
    /**
     * Stamps the same persistent navigation destinations, which one is current, and the
     * recycle-bin count onto whichever template is active. Every handler that swaps in its own
     * template calls this right after creating it, so the nav renders identically everywhere
     * instead of drifting page by page.
     */
    private function applyNav(string $moduleUrl, string $active): void
    {
        $this->Template->moduleUrl   = $moduleUrl;
        $this->Template->historyUrl  = $moduleUrl . '&view=history';
        $this->Template->settingsUrl = $moduleUrl . '&view=settings';
        $this->Template->usageUrl    = $moduleUrl . '&view=usage';
        $this->Template->minifyUrl   = $moduleUrl . '&view=minify';
        $this->Template->imagesUrl   = $moduleUrl . '&view=images';
        $this->Template->binUrl      = $moduleUrl . '&view=bin';
        // The edition is managed in Contao → Settings; this module only links there.
        $this->Template->licenseUrl  = System::getContainer()->get('router')->generate('contao_backend', ['do' => 'settings']);
        $this->Template->activeNav   = $active;
        $this->Template->binCount    = $this->countBin();
    }

    /**
     * Pending entries in the recycle bin, for the nav badge.
     *
     * Best-effort by design: a missing table (module installed but migrations not
     * run yet) or any DB hiccup must degrade to "no badge", never break the nav.
     */
    private function countBin(): int
    {
        try {
            /** @var BinStore $bin */
            $bin = System::getContainer()->get(BinStore::class);

            return $bin->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function refuse(EntitlementPolicy $policy, bool $isAjax, bool $paidRequired): void
    {
        if ($isAjax) {
            $this->earlyAjaxStatus   = 200;
            $this->earlyAjaxResponse = (string) json_encode($policy->refusal($paidRequired));

            return;
        }

        $this->renderError($paidRequired
            ? $this->uffLang('lic_notice_pro_required', 'This feature requires a Pro licence. Manage your licence under Contao → Settings → V-T.ONE Licence management → File Inspector.')
            : $this->uffLang('lic_notice_no_license', 'This plugin requires a licence. Activate it under Contao → Settings → V-T.ONE Licence management → File Inspector.'));
    }

    /**
     * Arms the per-invocation signal and claims the once-per-session entry signal. Both are sent on
     * kernel.terminate, after the page has already gone out, and neither can affect what the module
     * does either way.
     */
    private function armSignals(object $container): void
    {
        try {
            $container->get(UsageSignal::class)->arm();
            $container->get(SessionEntryNotice::class)->claim();
        } catch (\Throwable) {
            // A signal is never a reason to fail a backend page.
        }
    }

    /**
     * Re-checks the record in the background when its own signed deadline says it is due; never
     * blocks the page on failure.
     *
     * Whether it is due, and how often, is the registrar's decision — taken from the signature, not
     * from anything on this installation. This is only one of the two places that ask: the cron job
     * asks as well, so an installation nobody opens this module on is still re-checked.
     */
    private function refreshInBackground(object $container): void
    {
        try {
            if ($container->get(EditionRegistrar::class)->refreshIfDue()) {
                $container->get(EntitlementPolicy::class)->reset();
            }
        } catch (\Throwable) {
            // Best-effort: a re-check failure must not break the backend page.
        }
    }

    // ── AJAX action handlers ──────────────────────────────────────────────────

    private function handleAjax(object $container, string $action): void
    {
        match ($action) {
            'status'        => $this->handleAjaxStatus($container),
            'start'         => $this->handleAjaxStart($container),
            'tick'          => $this->handleAjaxTick($container),
            'cancel'        => $this->handleAjaxCancel($container),
            'evidence'      => $this->handleAjaxEvidence($container),
            'delete_start'   => $this->handleAjaxDeleteStart($container),
            'delete_tick'    => $this->handleAjaxDeleteTick($container),
            'delete_cancel'  => $this->handleAjaxDeleteCancel($container),
            'delete_status'  => $this->handleAjaxDeleteStatus($container),
            'restore_start'  => $this->handleAjaxRestoreStart($container),
            'restore_tick'   => $this->handleAjaxRestoreTick($container),
            'restore_cancel' => $this->handleAjaxRestoreCancel($container),
            'restore_status' => $this->handleAjaxRestoreStatus($container),
            default          => $this->sendAjaxError(400, $this->uffLang('ajax_unknown_action', 'Unknown action')),
        };
    }

    /**
     * GET ?fi_ajax=status — returns whether a scan is currently in progress,
     * allowing the page to resume polling an existing job after a page reload.
     */
    private function handleAjaxStatus(object $container): void
    {
        try {
            /** @var ScanJobStore $store */
            $store     = $container->get(ScanJobStore::class);
            $runningId = $store->getRunningJobId();

            if (null === $runningId) {
                $this->sendAjaxResponse(['status' => 'idle']);
                return;
            }

            $job = $store->load($runningId);

            if (null === $job || $job->isComplete() || $job->isFailed()) {
                if (null !== $job) {
                    $store->releaseLock($runningId);
                }
                $this->sendAjaxResponse(['status' => 'idle']);
                return;
            }

            $this->sendAjaxResponse(array_merge(
                ['status' => 'running', 'jobId' => $runningId],
                $this->jobToProgressData($job),
            ));
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax status');
            $this->sendAjaxError(500, $this->uffLang('ajax_scan_status_failed', 'Could not check scan status; please reload the page.'));
        }
    }

    /**
     * POST ?fi_ajax=start — allocate a new job, acquire the lock, and return
     * the job ID so the frontend can start polling.
     */
    private function handleAjaxStart(object $container): void
    {
        if (!$this->isPost()) {
            $this->sendAjaxError(405, $this->uffLang('ajax_method_not_allowed', 'Method Not Allowed'));
            return;
        }

        if (!$this->isValidRequestToken()) {
            $this->sendAjaxError(403, $this->uffLang('msg_invalid_token', 'Invalid request token'));
            return;
        }

        $mode     = ScanMode::tryFrom((string) ($_POST['mode'] ?? '')) ?? ScanMode::Normal;
        $operator = $this->resolveOperatorName();

        try {
            /** @var ScanJobStore $store */
            $store = $container->get(ScanJobStore::class);
            $store->purgeStale();

            // Reject if another scan is already active.
            $runningId = $store->getRunningJobId();

            if (null !== $runningId) {
                $existing = $store->load($runningId);

                if (null !== $existing && !$existing->isComplete() && !$existing->isFailed()) {
                    $this->sendAjaxResponse(array_merge(
                        ['status' => 'conflict', 'jobId' => $runningId, 'message' => $this->uffLang('ajax_scan_in_progress', 'A scan is already in progress.')],
                        $this->jobToProgressData($existing),
                    ));
                    return;
                }

                $store->releaseLock($runningId);
            }

            $job = $store->create($mode, $operator);

            if (!$store->acquireLock($job->id)) {
                $this->sendAjaxError(409, $this->uffLang('ajax_scan_lock_failed', 'Could not acquire scan lock; please try again.'));
                return;
            }

            $store->save($job);

            $this->sendAjaxResponse([
                'status' => 'started',
                'jobId'  => $job->id,
                'mode'   => $mode->value,
            ]);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax start');
            $this->sendAjaxError(500, $this->uffLang('ajax_scan_start_failed', 'Could not start the scan; please try again.'));
        }
    }

    /**
     * GET ?fi_ajax=tick&job=ID — advance one batch of the job identified by
     * the given ID and return updated progress data.
     *
     * The job ID is a 32-char random hex token; its unguessability serves as
     * the access control for this endpoint (no CSRF needed on a GET).
     */
    private function handleAjaxTick(object $container): void
    {
        $jobId = (string) Input::get('job');

        if ('' === $jobId) {
            $this->sendAjaxError(400, $this->uffLang('ajax_missing_job', 'Missing job parameter'));
            return;
        }

        try {
            /** @var ScanJobStore $store */
            $store = $container->get(ScanJobStore::class);
            $job   = $store->load($jobId);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax tick (load job)');
            $this->sendAjaxError(500, $this->uffLang('ajax_scan_resume_failed', 'Could not resume the scan; please try again.'));
            return;
        }

        if (null === $job) {
            $this->sendAjaxError(404, $this->uffLang('ajax_job_not_found', 'Job not found or expired'));
            return;
        }

        // Return immediately if the job has already reached a terminal state.
        if ($job->isComplete() || $job->isFailed()) {
            $store->releaseLock($jobId);
            $this->sendAjaxResponse($this->jobToProgressData($job));
            return;
        }

        try {
            /** @var ScanJobRunner $runner */
            $runner = $container->get(ScanJobRunner::class);
            $job    = $runner->tick($job);
            $store->save($job);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax tick');
            $job->phase = 'failed';
            $job->error = $this->uffLang('msg_scan_tick_failed', 'The scan failed unexpectedly; please try again.');

            try {
                $store->save($job);
            } catch (\Throwable) {
                // Cannot save error state — continue to release lock anyway.
            }
        }

        if ($job->isComplete() || $job->isFailed()) {
            $store->releaseLock($jobId);
        }

        $this->sendAjaxResponse($this->jobToProgressData($job));
    }

    /**
     * POST ?fi_ajax=cancel — abort a running job, delete its state file,
     * and release the global scan lock.
     */
    private function handleAjaxCancel(object $container): void
    {
        if (!$this->isPost()) {
            $this->sendAjaxError(405, $this->uffLang('ajax_method_not_allowed', 'Method Not Allowed'));
            return;
        }

        if (!$this->isValidRequestToken()) {
            $this->sendAjaxError(403, $this->uffLang('msg_invalid_token', 'Invalid request token'));
            return;
        }

        $jobId = (string) ($_POST['job'] ?? '');

        if ('' === $jobId) {
            $this->sendAjaxError(400, $this->uffLang('ajax_missing_job', 'Missing job parameter'));
            return;
        }

        try {
            /** @var ScanJobStore $store */
            $store = $container->get(ScanJobStore::class);
            $store->delete($jobId);

            $this->sendAjaxResponse(['status' => 'cancelled']);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax cancel');
            $this->sendAjaxError(500, $this->uffLang('ajax_scan_cancel_failed', 'Could not cancel the scan; please try again.'));
        }
    }

    // ── AJAX: async delete ─────────────────────────────────────────────────

    /**
     * POST ?fi_ajax=delete_start — receive the file selection, allocate a new
     * delete job, acquire the lock, and return the job ID.
     */
    private function handleAjaxDeleteStart(object $container): void
    {
        if (!$this->isPost()) {
            $this->sendAjaxError(405, $this->uffLang('ajax_method_not_allowed', 'Method Not Allowed'));
            return;
        }

        if (!$this->isValidRequestToken()) {
            $this->sendAjaxError(403, $this->uffLang('msg_invalid_token', 'Invalid request token'));
            return;
        }

        $rawSelection = $this->readRawSelection();

        if ([] === $rawSelection) {
            $this->sendAjaxError(400, $this->uffLang('ajax_no_files_selected', 'No files selected.'));
            return;
        }

        $operator = $this->resolveOperatorName();
        $scanMode = $this->readScanMode();

        try {
            /** @var DeleteJobStore $store */
            $store = $container->get(DeleteJobStore::class);
            $store->purgeStale();

            // Reject if another delete is already active.
            $runningId = $store->getRunningJobId();

            if (null !== $runningId) {
                $existing = $store->load($runningId);

                if (null !== $existing && !$existing->isComplete() && !$existing->isFailed()) {
                    $this->sendAjaxResponse([
                        'status'  => 'conflict',
                        'message' => $this->uffLang('ajax_delete_in_progress', 'A delete operation is already in progress.'),
                    ]);
                    return;
                }

                $store->releaseLock($runningId);
            }

            $job = $store->create($operator, $scanMode);
            $job->rawSelection = $rawSelection;

            if (!$store->acquireLock($job->id)) {
                $this->sendAjaxError(409, $this->uffLang('ajax_delete_lock_failed', 'Could not acquire delete lock; please try again.'));
                return;
            }

            $store->save($job);

            $this->sendAjaxResponse([
                'status' => 'started',
                'jobId'  => $job->id,
            ]);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax delete_start');
            $this->sendAjaxError(500, $this->uffLang('ajax_delete_start_failed', 'Could not start the delete operation; please try again.'));
        }
    }

    /**
     * GET ?fi_ajax=delete_tick&job=ID — advance one batch of the delete job
     * and return updated progress data.
     */
    private function handleAjaxDeleteTick(object $container): void
    {
        $jobId = (string) Input::get('job');

        if ('' === $jobId) {
            $this->sendAjaxError(400, $this->uffLang('ajax_missing_job', 'Missing job parameter'));
            return;
        }

        try {
            /** @var DeleteJobStore $store */
            $store = $container->get(DeleteJobStore::class);
            $job   = $store->load($jobId);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax delete_tick (load job)');
            $this->sendAjaxError(500, $this->uffLang('ajax_delete_resume_failed', 'Could not resume the delete operation; please try again.'));
            return;
        }

        if (null === $job) {
            $this->sendAjaxError(404, $this->uffLang('ajax_delete_job_not_found', 'Delete job not found or expired'));
            return;
        }

        if ($job->isComplete() || $job->isFailed()) {
            $store->releaseLock($jobId);
            $this->sendAjaxResponse($this->deleteJobToProgressData($job));
            return;
        }

        try {
            /** @var DeleteJobRunner $runner */
            $runner = $container->get(DeleteJobRunner::class);
            $job    = $runner->tick($job);
            $store->save($job);

            // Shown on the fresh results page the browser goes to next.
            if ($job->isComplete()) {
                $this->reportFilesInUse($job->inUse);
            }
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax delete_tick');
            $job->phase = 'failed';
            $job->error = $this->uffLang('msg_delete_tick_failed', 'The delete operation failed unexpectedly; please try again.');

            try {
                $store->save($job);
            } catch (\Throwable) {
                // Cannot save error state — continue to release lock anyway.
            }
        }

        if ($job->isComplete() || $job->isFailed()) {
            $store->releaseLock($jobId);
        }

        $this->sendAjaxResponse($this->deleteJobToProgressData($job));
    }

    /**
     * Tell the operator which selected files were kept because they are referenced now.
     *
     * @param array<string, string> $inUse path => where it is used
     */
    private function reportFilesInUse(array $inUse): void
    {
        if ([] === $inUse) {
            return;
        }

        $shown = [];
        foreach (\array_slice($inUse, 0, 5, true) as $path => $where) {
            $shown[] = htmlspecialchars($path . ' (' . $where . ')');
        }

        if (\count($inUse) > 5) {
            $shown[] = sprintf($this->uffLang('msg_in_use_more', '… and %d more'), \count($inUse) - 5);
        }

        Message::addInfo(sprintf(
            $this->uffLang('msg_in_use_kept', '%d selected file(s) were not deleted because they are in use now: %s. Run a new scan to see the current state.'),
            \count($inUse),
            implode(', ', $shown),
        ));
    }

    /**
     * POST ?fi_ajax=delete_cancel — abort a running delete job.
     */
    private function handleAjaxDeleteCancel(object $container): void
    {
        if (!$this->isPost()) {
            $this->sendAjaxError(405, $this->uffLang('ajax_method_not_allowed', 'Method Not Allowed'));
            return;
        }

        if (!$this->isValidRequestToken()) {
            $this->sendAjaxError(403, $this->uffLang('msg_invalid_token', 'Invalid request token'));
            return;
        }

        $jobId = (string) ($_POST['job'] ?? '');

        if ('' === $jobId) {
            $this->sendAjaxError(400, $this->uffLang('ajax_missing_job', 'Missing job parameter'));
            return;
        }

        try {
            /** @var DeleteJobStore $store */
            $store = $container->get(DeleteJobStore::class);
            $store->delete($jobId);

            $this->sendAjaxResponse(['status' => 'cancelled']);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax delete_cancel');
            $this->sendAjaxError(500, $this->uffLang('ajax_delete_cancel_failed', 'Could not cancel the delete operation; please try again.'));
        }
    }

    /**
     * GET ?fi_ajax=delete_status — check whether a delete is currently in progress.
     */
    private function handleAjaxDeleteStatus(object $container): void
    {
        try {
            /** @var DeleteJobStore $store */
            $store     = $container->get(DeleteJobStore::class);
            $runningId = $store->getRunningJobId();

            if (null === $runningId) {
                $this->sendAjaxResponse(['status' => 'idle']);
                return;
            }

            $job = $store->load($runningId);

            if (null === $job || $job->isComplete() || $job->isFailed()) {
                if (null !== $job) {
                    $store->releaseLock($runningId);
                }
                $this->sendAjaxResponse(['status' => 'idle']);
                return;
            }

            $this->sendAjaxResponse(array_merge(
                ['status' => 'running', 'jobId' => $runningId],
                $this->deleteJobToProgressData($job),
            ));
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax delete_status');
            $this->sendAjaxError(500, $this->uffLang('ajax_delete_status_failed', 'Could not check delete status; please reload the page.'));
        }
    }

    /**
     * Build the JSON progress payload for a DeleteJob (mirrors jobToProgressData).
     *
     * @return array<string, mixed>
     */
    private function deleteJobToProgressData(DeleteJob $job): array
    {
        $status = $job->isComplete() ? 'complete' : ($job->isFailed() ? 'failed' : 'running');

        return [
            'status'          => $status,
            'phase'           => $job->phaseKey(),
            'phaseLabel'      => $this->uffLang('delete_phase_' . $job->phase, $job->phaseLabel()),
            'phaseNumber'     => $job->phaseNumber(),
            'totalPhases'     => $job->totalPhases(),
            'processedItems'  => $job->processedItems,
            'totalItems'      => $job->totalItems,
            'progressPercent' => round($job->progressPercent(), 1),
            'deletedCount'    => $job->deletedCount,
            'failedCount'     => $job->failedCount,
            'bytesFreed'      => $job->bytesFreed,
            'scanMode'        => $job->scanMode,
            'error'           => $job->error,
        ];
    }

    // ── Restore AJAX handlers ─────────────────────────────────────────────────

    /**
     * POST ?fi_ajax=restore_start — receive the bin entry IDs, detect conflicts,
     * allocate a new restore job, acquire the lock, and return the job ID.
     *
     * If conflicts are detected, the response carries them so the JS can fall
     * back to the synchronous conflict-resolution form.
     */
    private function handleAjaxRestoreStart(object $container): void
    {
        if (!$this->isPost()) {
            $this->sendAjaxError(405, $this->uffLang('ajax_method_not_allowed', 'Method Not Allowed'));
            return;
        }

        if (!$this->isValidRequestToken()) {
            $this->sendAjaxError(403, $this->uffLang('msg_invalid_token', 'Invalid request token'));
            return;
        }

        $ids = $this->readBinIds();

        if ([] === $ids) {
            $this->sendAjaxError(400, $this->uffLang('ajax_no_files_selected', 'No files selected.'));
            return;
        }

        $operator = $this->resolveOperatorName();

        try {
            /** @var BinStore $bin */
            $bin = $container->get(BinStore::class);

            // Conflict detection runs synchronously — it is a fast DB query.
            $conflicts = $bin->detectConflicts($ids);

            if ([] !== $conflicts) {
                // Fall back to the synchronous conflict-resolution flow.
                $this->sendAjaxResponse([
                    'status'    => 'conflicts',
                    'conflicts' => \count($conflicts),
                ]);
                return;
            }

            /** @var RestoreJobStore $store */
            $store = $container->get(RestoreJobStore::class);
            $store->purgeStale();

            // Reject if another restore is already active.
            $runningId = $store->getRunningJobId();

            if (null !== $runningId) {
                $existing = $store->load($runningId);

                if (null !== $existing && !$existing->isComplete() && !$existing->isFailed()) {
                    $this->sendAjaxResponse([
                        'status'  => 'conflict',
                        'message' => $this->uffLang('ajax_restore_in_progress', 'A restore operation is already in progress.'),
                    ]);
                    return;
                }

                $store->releaseLock($runningId);
            }

            $job = $store->create($operator);
            $job->ids        = $ids;
            $job->totalItems = \count($ids);

            if (!$store->acquireLock($job->id)) {
                $this->sendAjaxError(409, $this->uffLang('ajax_restore_lock_failed', 'Could not acquire restore lock; please try again.'));
                return;
            }

            $store->save($job);

            $this->sendAjaxResponse([
                'status' => 'started',
                'jobId'  => $job->id,
            ]);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax restore_start');
            $this->sendAjaxError(500, $this->uffLang('ajax_restore_start_failed', 'Could not start the restore operation; please try again.'));
        }
    }

    /**
     * GET ?fi_ajax=restore_tick&job=ID — advance one batch of the restore job
     * and return updated progress data.
     */
    private function handleAjaxRestoreTick(object $container): void
    {
        $jobId = (string) Input::get('job');

        if ('' === $jobId) {
            $this->sendAjaxError(400, $this->uffLang('ajax_missing_job', 'Missing job parameter'));
            return;
        }

        try {
            /** @var RestoreJobStore $store */
            $store = $container->get(RestoreJobStore::class);
            $job   = $store->load($jobId);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax restore_tick (load job)');
            $this->sendAjaxError(500, $this->uffLang('ajax_restore_resume_failed', 'Could not resume the restore operation; please try again.'));
            return;
        }

        if (null === $job) {
            $this->sendAjaxError(404, $this->uffLang('ajax_restore_job_not_found', 'Restore job not found or expired'));
            return;
        }

        if ($job->isComplete() || $job->isFailed()) {
            $store->releaseLock($jobId);
            $this->sendAjaxResponse($this->restoreJobToProgressData($job));
            return;
        }

        try {
            /** @var RestoreJobRunner $runner */
            $runner = $container->get(RestoreJobRunner::class);
            $job    = $runner->tick($job);
            $store->save($job);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax restore_tick');
            $job->phase = 'failed';
            $job->error = $this->uffLang('msg_restore_tick_failed', 'The restore operation failed unexpectedly; please try again.');

            try {
                $store->save($job);
            } catch (\Throwable) {
                // Cannot save error state — continue to release lock anyway.
            }
        }

        if ($job->isComplete() || $job->isFailed()) {
            $store->releaseLock($jobId);
        }

        $this->sendAjaxResponse($this->restoreJobToProgressData($job));
    }

    /**
     * POST ?fi_ajax=restore_cancel — abort a running restore job.
     */
    private function handleAjaxRestoreCancel(object $container): void
    {
        if (!$this->isPost()) {
            $this->sendAjaxError(405, $this->uffLang('ajax_method_not_allowed', 'Method Not Allowed'));
            return;
        }

        if (!$this->isValidRequestToken()) {
            $this->sendAjaxError(403, $this->uffLang('msg_invalid_token', 'Invalid request token'));
            return;
        }

        $jobId = (string) ($_POST['job'] ?? '');

        if ('' === $jobId) {
            $this->sendAjaxError(400, $this->uffLang('ajax_missing_job', 'Missing job parameter'));
            return;
        }

        try {
            /** @var RestoreJobStore $store */
            $store = $container->get(RestoreJobStore::class);
            $store->delete($jobId);

            $this->sendAjaxResponse(['status' => 'cancelled']);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax restore_cancel');
            $this->sendAjaxError(500, $this->uffLang('ajax_restore_cancel_failed', 'Could not cancel the restore operation; please try again.'));
        }
    }

    /**
     * GET ?fi_ajax=restore_status — check whether a restore is currently in progress.
     */
    private function handleAjaxRestoreStatus(object $container): void
    {
        try {
            /** @var RestoreJobStore $store */
            $store     = $container->get(RestoreJobStore::class);
            $runningId = $store->getRunningJobId();

            if (null === $runningId) {
                $this->sendAjaxResponse(['status' => 'idle']);
                return;
            }

            $job = $store->load($runningId);

            if (null === $job || $job->isComplete() || $job->isFailed()) {
                if (null !== $job) {
                    $store->releaseLock($runningId);
                }
                $this->sendAjaxResponse(['status' => 'idle']);
                return;
            }

            $this->sendAjaxResponse(array_merge(
                ['status' => 'running', 'jobId' => $runningId],
                $this->restoreJobToProgressData($job),
            ));
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'ajax restore_status');
            $this->sendAjaxError(500, $this->uffLang('ajax_restore_status_failed', 'Could not check restore status; please reload the page.'));
        }
    }

    /**
     * Build the JSON progress payload for a RestoreJob.
     *
     * @return array<string, mixed>
     */
    private function restoreJobToProgressData(RestoreJob $job): array
    {
        $status = $job->isComplete() ? 'complete' : ($job->isFailed() ? 'failed' : 'running');

        return [
            'status'          => $status,
            'phase'           => $job->phaseKey(),
            'phaseLabel'      => $this->uffLang('restore_phase_' . $job->phase, $job->phaseLabel()),
            'phaseNumber'     => $job->phaseNumber(),
            'totalPhases'     => $job->totalPhases(),
            'processedItems'  => $job->processedItems,
            'totalItems'      => $job->totalItems,
            'progressPercent' => round($job->progressPercent(), 1),
            'restoredCount'   => $job->restoredCount,
            'failedCount'     => $job->failedCount,
            'skippedCount'    => $job->skippedCount,
            'error'           => $job->error,
        ];
    }

    /**
     * GET ?fi_ajax=evidence&scan=ID&file=PATH — load one ScanResult from a saved
     * scan and return its full evidence/uncertainty data as JSON for the modal.
     *
     * No CSRF required: the scan ID is numeric and file path is matched against
     * stored data only — no filesystem access is performed.
     */
    private function handleAjaxEvidence(object $container): void
    {
        $scanId = (int) ($_GET['scan'] ?? 0);
        $path   = str_replace("\0", '', (string) ($_GET['file'] ?? ''));

        if ($scanId <= 0 || '' === $path) {
            $this->sendAjaxError(400, $this->uffLang('ajax_missing_parameters', 'Missing parameters'));
            return;
        }

        try {
            /** @var ScanRepository $repo */
            $repo    = $container->get(ScanRepository::class);
            $matched = $repo->loadResultForFile($scanId, $path);
        } catch (\Throwable) {
            $matched = null;
        }

        if (null === $matched) {
            $this->sendAjaxError(404, $this->uffLang('ajax_scan_or_file_not_found', 'Scan or file not found'));
            return;
        }

        // The Evidence Viewer payload contains translated, plain-language
        // strings (kind / where). The template normally loads this language
        // file, but AJAX responses skip template rendering, so load it here.
        System::loadLanguageFile('be_file_inspector');

        $this->sendAjaxResponse($this->resultToEvidenceData($matched));
    }

    /**
     * Encode a ScanResult into the JSON payload sent to the Evidence Viewer modal.
     *
     * @return array<string, mixed>
     */
    private function resultToEvidenceData(ScanResult $result): array
    {
        return [
            'path'               => $result->path,
            'size'               => $result->size,
            'modifiedAt'         => $result->modifiedAt->format('c'),
            'status'             => $result->status->value,
            'statusLabel'        => $result->status->label(),
            'uuid'               => $result->uuid,
            'totalEvidenceCount' => $result->totalEvidenceCount,
            'evidence'           => array_map(
                fn (ReferenceEvidence $e): array => $this->humanizeEvidence($e),
                $result->evidence,
            ),
            'uncertaintyReasons' => array_map(
                static fn (UncertaintyReason $u): array => [
                    'reasonType'     => $u->reasonType,
                    'location'       => $u->location,
                    'snippet'        => $u->snippet,
                    'explanation'    => $u->explanation,
                    'candidateCount' => $u->candidateCount,
                ],
                $result->uncertaintyReasons,
            ),
        ];
    }

    /**
     * Encode one ReferenceEvidence for the Evidence Viewer, enriching it with
     * plain-language fields for non-technical operators:
     *
     *   kind  — what *kind* of reference this is ("Chosen in a file-selection
     *           field", "Referenced from a stylesheet", …)
     *   where — a human-readable location ("Products → “Bundle ZIP” field
     *           (record #25)" or "In file “app.css”, line 15")
     *
     * The raw technical fields (table, column, matchType, matchedValue,
     * describe) are kept so the JS can still expose them under a collapsible
     * "technical details" section.
     *
     * @return array<string, mixed>
     */
    private function humanizeEvidence(ReferenceEvidence $e): array
    {
        return [
            'table'        => $e->table,
            'column'       => $e->column,
            'recordId'     => (string) $e->recordId,
            'matchedValue' => $e->matchedValue,
            'matchType'    => $e->matchType,
            'describe'     => $e->describe(),
            'type'         => $this->friendlyType($e),
            'kind'         => $this->friendlyMatchKind($e->matchType),
            'where'        => $this->friendlyLocation($e),
        ];
    }

    /**
     * Concise, plain-language "Type" for an evidence item — Database, CSS, PHP,
     * Twig, … — shown as a badge in the Evidence Viewer so operators can tell at
     * a glance where a reference lives without reading the raw match type.
     */
    private function friendlyType(ReferenceEvidence $e): string
    {
        if (str_starts_with($e->matchType, 'source_')) {
            return $this->sourceTypeFromPath($e->table);
        }

        if (str_starts_with($e->matchType, 'css_') || str_starts_with($e->matchType, 'scss_')) {
            return $this->uffLang('ev_type_css', 'CSS');
        }

        // Everything else is a reference stored in the database.
        return $this->uffLang('ev_type_database', 'Database');
    }

    /** Derive a friendly Type from a source-file path's extension. */
    private function sourceTypeFromPath(string $path): string
    {
        return match (strtolower(pathinfo($path, \PATHINFO_EXTENSION))) {
            'php'                          => $this->uffLang('ev_type_php', 'PHP'),
            'twig'                         => $this->uffLang('ev_type_twig', 'Twig'),
            'html5', 'html', 'htm'         => $this->uffLang('ev_type_html', 'HTML'),
            'css', 'scss', 'sass', 'less'  => $this->uffLang('ev_type_css', 'CSS'),
            'js', 'mjs', 'cjs', 'ts'       => $this->uffLang('ev_type_js', 'JavaScript'),
            'json'                         => $this->uffLang('ev_type_json', 'JSON'),
            'yaml', 'yml'                  => $this->uffLang('ev_type_yaml', 'YAML'),
            'xml'                          => $this->uffLang('ev_type_xml', 'XML'),
            default                        => $this->uffLang('ev_type_source', 'Source file'),
        };
    }

    /** Map a technical match-type classifier to a plain-language phrase. */
    private function friendlyMatchKind(string $matchType): string
    {
        $inSource = str_starts_with($matchType, 'source_');
        $base     = $inSource ? substr($matchType, \strlen('source_')) : $matchType;

        $label = match ($base) {
            'dca_file_field'                         => $this->uffLang('ev_kind_dca_file_field', 'Chosen in a file-selection field'),
            'insert_tag_uuid', 'insert_tag_path'     => $this->uffLang('ev_kind_insert_tag', 'Inserted with a file insert-tag'),
            'html_attribute'                         => $this->uffLang('ev_kind_html_attribute', 'Linked or embedded in page content'),
            'css_url'                                => $this->uffLang('ev_kind_css_url', 'Referenced from a stylesheet'),
            'css_import', 'scss_use', 'scss_forward' => $this->uffLang('ev_kind_css_import', 'Imported by a stylesheet'),
            'bare_path'                              => $this->uffLang('ev_kind_bare_path', 'Mentioned by its file path'),
            'db_path'                                => $this->uffLang('ev_kind_db_path', 'Stored as a file path in a database field'),
            'db_uuid'                                => $this->uffLang('ev_kind_db_uuid', 'Stored by its UUID in a database field'),
            default                                  => $this->uffLang('ev_kind_default', 'Reference found'),
        };

        return $inSource
            ? sprintf($this->uffLang('ev_kind_in_source', '%s (in a template / source file)'), $label)
            : $label;
    }

    /** Build a human-readable location string for an evidence item. */
    private function friendlyLocation(ReferenceEvidence $e): string
    {
        // File-based evidence (CSS dependency or deep-scan source hit) is
        // encoded by ReferenceEvidence::describe() as "path:line".
        if (str_starts_with($e->matchType, 'source_')
            || str_starts_with($e->matchType, 'css_')
            || str_starts_with($e->matchType, 'scss_')) {
            $file = basename($e->table);
            $line = (string) $e->recordId;

            return ('' !== $line && '?' !== $line)
                ? sprintf($this->uffLang('ev_loc_in_file_line', 'In file “%s”, line %s'), $file, $line)
                : sprintf($this->uffLang('ev_loc_in_file', 'In file “%s”'), $file);
        }

        // Database reference — resolve the DCA field label and a friendly area name.
        $field = $this->dcaFieldLabel($e->table, $e->column);
        $area  = $this->friendlyTableName($e->table);
        $id    = (string) $e->recordId;

        $base = ('' !== $id && '?' !== $id)
            ? sprintf($this->uffLang('ev_loc_db_field_id', '%s → “%s” field (record #%s)'), $area, $field, $id)
            : sprintf($this->uffLang('ev_loc_db_field', '%s → “%s” field'), $area, $field);

        // Append the parent chain (e.g. "in Article #12 → Page #5") so the
        // operator can navigate to the referencing record in the backend.
        $chain = $this->resolveParentChain($e->table, $id);

        if ('' !== $chain) {
            $base .= sprintf($this->uffLang('ev_loc_parent_chain', ' · in %s'), $chain);
        }

        return $base;
    }

    /**
     * Walk up the pid/ptable chain of a record and build a human-readable trail
     * of parent records, e.g. "Article #12 → Page #5 → Page #1".
     *
     * Parent tables are resolved from the row's `ptable` column (dynamic
     * parents, e.g. tl_content) or a small map of known static relationships
     * (e.g. tl_article → tl_page). When the parent table cannot be determined
     * but a pid exists, the raw parent id is still shown so the record remains
     * locatable, then the walk stops.
     */
    private function resolveParentChain(string $table, string $recordId): string
    {
        if ('' === $recordId || '?' === $recordId || !ctype_digit($recordId)) {
            return '';
        }

        try {
            $db = System::getContainer()->get('database_connection');
        } catch (\Throwable) {
            return '';
        }

        if (!$db instanceof Connection) {
            return '';
        }

        $chain        = [];
        $currentTable = $table;
        $currentId    = (int) $recordId;
        $seen         = [];

        for ($depth = 0; $depth < 4; ++$depth) {
            $key = $currentTable . ':' . $currentId;

            if (isset($seen[$key])) {
                break;  // cycle guard (self-nested tables such as tl_page)
            }

            $seen[$key] = true;

            $row = $this->fetchParentRow($db, $currentTable, $currentId);

            if (null === $row || (int) ($row['pid'] ?? 0) <= 0) {
                break;
            }

            $parentId = (int) $row['pid'];
            $ptable   = isset($row['ptable']) ? (string) $row['ptable'] : '';
            $parent   = '' !== $ptable ? $ptable : $this->defaultParentTable($currentTable);

            if (null === $parent) {
                // Unknown parent table — still surface the id, then stop.
                $chain[] = sprintf($this->uffLang('ev_loc_parent_generic', 'parent record #%d'), $parentId);
                break;
            }

            $title        = $this->recordTitle($db, $parent, $parentId);
            $chain[]      = '' !== $title
                ? sprintf('%s “%s” #%d', $this->friendlyTableName($parent), $title, $parentId)
                : sprintf('%s #%d', $this->friendlyTableName($parent), $parentId);
            $currentTable = $parent;
            $currentId    = $parentId;
        }

        return implode(' → ', $chain);
    }

    /**
     * A short display title for a parent record (page, article, archive …), or ''
     * when the table has no title-like column. IDs alone mean nothing to an editor.
     */
    private function recordTitle(Connection $db, string $table, int $id): string
    {
        $cols = $this->tableColumns($db, $table);

        foreach (['title', 'name', 'headline'] as $column) {
            if (!isset($cols[$column])) {
                continue;
            }

            try {
                $value = $db->fetchOne(
                    sprintf('SELECT %s FROM %s WHERE id = ? LIMIT 1', $db->quoteIdentifier($column), $db->quoteIdentifier($table)),
                    [$id],
                );
            } catch (\Throwable) {
                return '';
            }

            // tl_content.headline and similar inputUnit fields are serialized ['value' => …, 'unit' => …].
            $data  = \is_string($value) ? @unserialize($value, ['allowed_classes' => false]) : false;
            $value = \is_array($data) ? ($data['value'] ?? '') : $value;
            $value = trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return mb_strlen($value) > 40 ? mb_substr($value, 0, 39) . '…' : $value;
        }

        return '';
    }

    /**
     * Fetch the pid (and ptable, if present) of a single record. Returns null
     * if the table has no pid column, the record is missing, or the query fails.
     *
     * @return array<string, mixed>|null
     */
    private function fetchParentRow(Connection $db, string $table, int $id): ?array
    {
        $cols = $this->tableColumns($db, $table);

        if (!isset($cols['pid'])) {
            return null;
        }

        $select = ['pid'];

        if (isset($cols['ptable'])) {
            $select[] = 'ptable';
        }

        try {
            $row = $db->fetchAssociative(
                sprintf(
                    'SELECT %s FROM %s WHERE id = ? LIMIT 1',
                    implode(', ', $select),
                    $db->quoteIdentifier($table),
                ),
                [$id],
            );
        } catch (\Throwable) {
            return null;
        }

        return \is_array($row) ? $row : null;
    }

    /**
     * Lowercased set of column names for a table, cached per request.
     *
     * @return array<string, bool>
     */
    private function tableColumns(Connection $db, string $table): array
    {
        if (isset($this->tableColumnCache[$table])) {
            return $this->tableColumnCache[$table];
        }

        $cols = [];

        if (1 === preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            try {
                foreach ($db->createSchemaManager()->listTableColumns($table) as $col) {
                    $cols[strtolower($col->getName())] = true;
                }
            } catch (\Throwable) {
                $cols = [];
            }
        }

        return $this->tableColumnCache[$table] = $cols;
    }

    /**
     * Known static parent relationships for core tables that do not carry a
     * `ptable` column. Returns null when the parent table is unknown.
     */
    private function defaultParentTable(string $table): ?string
    {
        return match ($table) {
            'tl_page'            => 'tl_page',          // self-nested page tree
            'tl_article'         => 'tl_page',
            'tl_form_field'      => 'tl_form',
            'tl_news'            => 'tl_news_archive',
            'tl_calendar_events' => 'tl_calendar',
            'tl_faq'             => 'tl_faq_category',
            default              => null,
        };
    }

    /** Read a FI backend language string, falling back to the given default. */
    private function uffLang(string $key, string $fallback): string
    {
        $value = $GLOBALS['TL_LANG']['FI'][$key] ?? null;

        return (\is_string($value) && '' !== $value) ? $value : $fallback;
    }

    /**
     * Resolve a column's human label from its table's DCA, falling back to a
     * prettified column name if the DCA or label is unavailable.
     */
    private function dcaFieldLabel(string $table, string $column): string
    {
        try {
            Controller::loadDataContainer($table);
            System::loadLanguageFile($table);
        } catch (\Throwable) {
            // DCA not loadable in this context — fall through to the fallback.
        }

        $label = $GLOBALS['TL_DCA'][$table]['fields'][$column]['label'][0] ?? null;

        if (\is_string($label) && '' !== $label) {
            return $label;
        }

        return ucfirst(str_replace('_', ' ', $column));
    }

    /**
     * Turn a technical table name into a friendlier display name.
     *
     * Resolution order:
     *   1. An explicit entry in the $GLOBALS['TL_LANG']['FI']['table_names']
     *      map (defined in the language file; editable per project so custom
     *      tables like tl_tc_product can get a proper label).
     *   2. Otherwise prettify the identifier: drop the "tl_" prefix and
     *      title-case the remainder.
     */
    private function friendlyTableName(string $table): string
    {
        $map = $GLOBALS['TL_LANG']['FI']['table_names'] ?? null;

        if (\is_array($map) && isset($map[$table]) && \is_string($map[$table]) && '' !== $map[$table]) {
            return $map[$table];
        }

        $name = preg_replace('/^tl_/', '', $table) ?? $table;

        return ucwords(str_replace('_', ' ', $name));
    }

    // ── AJAX helpers ──────────────────────────────────────────────────────────

    /**
     * Build the progress payload included in every tick / status response.
     *
     * @return array<string, mixed>
     */
    private function jobToProgressData(ScanJob $job): array
    {
        $status = $job->isComplete() ? 'complete' : ($job->isFailed() ? 'failed' : 'running');

        return [
            'status'          => $status,
            'phase'           => $job->phaseKey(),
            'phaseLabel'      => $this->uffLang('async_phase_' . $job->phase, $job->phaseLabel()),
            'phaseNumber'     => $job->phaseNumber(),
            'totalPhases'     => $job->totalPhases(),
            'processedItems'  => $job->processedItems,
            'totalItems'      => $job->totalItems,
            'progressPercent' => round($job->progressPercent(), 1),
            'scanId'          => $job->savedScanId,
            'error'           => $job->error,
        ];
    }

    /** @param array<string, mixed> $data */
    private function sendAjaxResponse(array $data): void
    {
        $this->earlyAjaxResponse = json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function sendAjaxError(int $httpStatus, string $message): void
    {
        $this->earlyAjaxStatus   = $httpStatus;
        $this->earlyAjaxResponse = json_encode([
            'status'  => 'error',
            'message' => $message,
            'code'    => $httpStatus,
        ], \JSON_THROW_ON_ERROR);
    }

    // ── GET action handlers ───────────────────────────────────────────────────

    private function handleHistory(object $container, string $moduleUrl): void
    {
        $this->Template = $this->newTemplate('be_file_inspector_history');

        try {
            /** @var ScanRepository $repo */
            $repo    = $container->get(ScanRepository::class);
            $records = $repo->listRecent(30);
        } catch (\Throwable) {
            $records = [];
        }

        try {
            /** @var RetentionStore $retentionStore */
            $retentionStore = $container->get(RetentionStore::class);
            $retention      = $retentionStore->load();
        } catch (\Throwable) {
            $retention = ['enabled' => RetentionStore::DEFAULT_ENABLED, 'maxAgeDays' => RetentionStore::DEFAULT_MAX_AGE_DAYS];
        }

        $this->applyNav($moduleUrl, 'history');
        $this->Template->records   = $records;
        $this->Template->csrfToken = $this->getCsrfTokenValue();
        $this->Template->retention = $retention;
    }

    private function handleScanDelete(object $container, string $historyUrl): void
    {
        $id = (int) ($_POST['fi_scan_id'] ?? 0);

        if ($id <= 0) {
            Message::addError($this->uffLang('msg_scan_invalid_id', 'Invalid scan id. Nothing was deleted.'));
            $this->earlyRedirectUrl = $historyUrl;
            return;
        }

        try {
            /** @var ScanRepository $repo */
            $repo = $container->get(ScanRepository::class);
            $repo->delete($id);
            Message::addConfirmation(sprintf($this->uffLang('msg_scan_deleted', 'Scan #%d deleted.'), $id));
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'scan delete');
            Message::addError(sprintf($this->uffLang('msg_scan_delete_failed', 'Could not delete scan: %s'), $this->uffLang('msg_generic_error_detail', 'please try again or check the server logs')));
        }

        $this->earlyRedirectUrl = $historyUrl;
    }

    private function handleRetentionSave(object $container, string $historyUrl): void
    {
        $enabled = isset($_POST['fi_retention_enabled']) && '1' === (string) $_POST['fi_retention_enabled'];
        $days    = (int) ($_POST['fi_retention_days'] ?? RetentionStore::DEFAULT_MAX_AGE_DAYS);

        try {
            /** @var RetentionStore $store */
            $store = $container->get(RetentionStore::class);
            $store->save(['enabled' => $enabled, 'maxAgeDays' => $days]);

            // Apply the new policy immediately so the list reflects it on redirect.
            /** @var ScanRetentionManager $retention */
            $retention = $container->get(ScanRetentionManager::class);
            $retention->cleanup();

            Message::addConfirmation($this->uffLang('msg_retention_saved', 'History retention settings saved.'));
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'retention save');
            Message::addError(sprintf($this->uffLang('msg_retention_failed', 'Could not save retention settings: %s'), $this->uffLang('msg_generic_error_detail', 'please try again or check the server logs')));
        }

        $this->earlyRedirectUrl = $historyUrl;
    }

    private function handleDetail(object $container, string $moduleUrl, string $scanUrl): void
    {
        $id = (int) Input::get('id');

        try {
            /** @var ScanRepository $repo */
            $repo     = $container->get(ScanRepository::class);
            $record   = $repo->loadRecord($id);
            $metadata = $repo->loadMetadata($id);
        } catch (\Throwable) {
            $record   = null;
            $metadata = null;
        }

        if (null === $record) {
            $this->renderError(sprintf($this->uffLang('msg_scan_not_found', 'Scan record #%d not found.'), $id));
            $this->Template->hasRun       = false;
            $this->Template->report       = null;
            $this->Template->scanMode     = ScanMode::Normal;
            $this->Template->isHistorical = false;
            return;
        }

        $projectDir = (string) $container->getParameter('kernel.project_dir');

        try {
            /** @var SettingsStore $settingsStore */
            $settingsStore   = $container->get(SettingsStore::class);
            $currentSettings = $settingsStore->load();
        } catch (\Throwable) {
            $currentSettings = null;
        }

        $this->Template = $this->newTemplate('be_file_inspector_detail');
        $this->applyNav($moduleUrl, 'history');
        $this->Template->record          = $record;
        $this->Template->metadata        = $metadata;
        $this->Template->scanUrl         = $scanUrl;
        $this->Template->hasResults      = $record->hasStoredResults($projectDir);
        $this->Template->currentSettings = $currentSettings;
    }

    private function handleViewScan(object $container, string $moduleUrl, string $scanUrl): void
    {
        $id = (int) Input::get('id');

        try {
            /** @var ScanRepository $repo */
            $repo   = $container->get(ScanRepository::class);
            $report = $repo->loadReport($id);
        } catch (\Throwable) {
            $report = null;
        }

        if (null === $report) {
            $this->renderError(sprintf($this->uffLang('msg_scan_not_found_results', 'Scan record #%d not found or its results file is missing.'), $id));
            $this->Template->hasRun       = false;
            $this->Template->report       = null;
            $this->Template->scanMode     = ScanMode::Normal;
            $this->Template->isHistorical = false;
            return;
        }

        // A scan the operator just ran lands here too; only an older one is "historical".
        try {
            $isHistorical = $id !== $repo->latestId();
        } catch (\Throwable) {
            $isHistorical = true;
        }

        $this->Template->hasRun       = true;
        $this->Template->report       = $report;
        $this->Template->scanMode     = $report->scanMode;
        $this->Template->isHistorical = $isHistorical;
        $this->Template->moduleUrl    = $moduleUrl;
        $this->Template->scanUrl      = $scanUrl;
        $this->Template->csrfToken    = $this->getCsrfTokenValue();
        $this->Template->scanId       = $id;
    }

    // ── POST action handlers ──────────────────────────────────────────────────

    private function handleZip(CleanupService $cleanup): void
    {
        ['summary' => $summary] = $cleanup->buildSummary($this->readRawSelection());

        if (0 === $summary->totalCount) {
            $this->renderError($this->uffLang('msg_no_valid_files', 'No valid files found in the selection. The files may have already been deleted.'));
            return;
        }

        try {
            $zipPath = $cleanup->createZip($summary);
        } catch (\RuntimeException $e) {
            $this->logInternalError($e, 'zip creation');
            $this->renderError(sprintf($this->uffLang('msg_zip_failed', 'Could not create ZIP export: %s'), $this->uffLang('msg_generic_error_detail', 'please try again or check the server logs')));
            return;
        }

        $this->earlyZipPath     = $zipPath;
        $this->earlyZipFilename = 'fi_export_' . date('Ymd_His') . '.zip';
    }

    private function handleDelete(CleanupService $cleanup, string $scanUrl): void
    {
        $rawSelection = $this->readRawSelection();
        $mode         = $this->readScanMode();

        if ([] === $rawSelection) {
            $this->renderScanError($scanUrl, $this->uffLang('msg_no_files_deletion', 'No files found in the deletion request. Nothing was deleted.'));
            return;
        }

        ['summary' => $summary, 'invalidPaths' => $invalid] = $cleanup->buildSummary($rawSelection);

        if (0 === $summary->totalCount) {
            Message::addInfo($this->uffLang('msg_no_valid_remained', 'No valid files remained in the selection. Nothing was deleted (files may have already been removed).'));
            $this->earlyRedirectUrl = $this->scanUrlWithMode($scanUrl, $mode);
            return;
        }

        // buildSummary() silently caps the batch at MAX_BATCH_SIZE and shunts the
        // overflow (plus any invalid paths) into $invalid. With the review page gone,
        // surface that here so a >500 selection never drops files without a word.
        if ([] !== $invalid) {
            Message::addInfo(sprintf(
                $this->uffLang('msg_some_excluded', '%d selected item(s) were skipped (over the %d-file batch limit, outside the upload directory, or already gone).'),
                \count($invalid),
                CleanupService::MAX_BATCH_SIZE,
            ));
        }

        // The page may be stale: never delete a file that is referenced right now.
        [$summary, $inUse] = System::getContainer()->get(InUseGuard::class)->withoutFilesInUse($summary);
        $this->reportFilesInUse($inUse);

        if (0 === $summary->totalCount) {
            $this->earlyRedirectUrl = $this->scanUrlWithMode($scanUrl, $mode);
            return;
        }

        $operator = $this->resolveOperatorName();
        $result   = $cleanup->deleteFiles($summary, $operator);

        if ($result->deletedCount > 0) {
            Message::addConfirmation(sprintf(
                $this->uffLang('msg_files_deleted', '%d file(s) (%s) moved to the recycle bin.'),
                $result->deletedCount,
                System::getReadableSize($result->totalBytesFreed),
            ));
        }

        if ($result->failedCount > 0) {
            Message::addError(sprintf(
                $this->uffLang('msg_files_delete_failed', '%d file(s) could not be deleted. Check the deletion log at var/log/file_inspector/deletions.log for details.'),
                $result->failedCount,
            ));
        }

        // Back to a fresh scan in the same mode, not the landing page, so the
        // operator sees the updated findings (mirrors handleExportDeleteConfirm()).
        $this->earlyRedirectUrl = $this->scanUrlWithMode($scanUrl, $mode);
    }

    /**
     * POST fi_action=fi_minify — validate the selection, minify each file in place (backing up
     * the original first), then redirect back to the list.
     *
     * Deliberately not wrapped in try/catch: EntitlementDeniedException thrown by
     * MinifyService::minifyFiles()'s own mustAllow() boundary must propagate up to compile()'s
     * existing catch block and render as a proper refusal, exactly like handleDelete().
     */
    private function handleMinifyAction(MinifyService $minify, string $minifyUrl): void
    {
        $rawPaths = $this->readMinifySelection();

        if ([] === $rawPaths) {
            Message::addInfo($this->uffLang('msg_minify_no_selection', 'No files selected. Nothing was minified.'));
            $this->earlyRedirectUrl = $minifyUrl;
            return;
        }

        ['summary' => $summary, 'invalidPaths' => $invalid] = $minify->buildSelection($rawPaths);

        if (0 === $summary->totalCount) {
            Message::addInfo($this->uffLang('msg_minify_no_valid', 'No valid CSS/JS files remained in the selection (they may have already been removed).'));
            $this->earlyRedirectUrl = $minifyUrl;
            return;
        }

        if ([] !== $invalid) {
            Message::addInfo(sprintf(
                $this->uffLang('msg_minify_some_excluded', '%d selected item(s) were skipped (not a CSS/JS file, outside the upload directory, over the batch limit, or already gone).'),
                \count($invalid),
            ));
        }

        $operator = $this->resolveOperatorName();
        $result   = $minify->minifyFiles($summary, $operator);

        try {
            System::getContainer()->get(MinifyBackupStore::class)->purgeOldBatches();
        } catch (\Throwable) {
            // Retention is best-effort; never block the redirect on it.
        }

        if ($result->minifiedCount > 0) {
            Message::addConfirmation(sprintf(
                $this->uffLang('msg_minify_done', '%d file(s) minified, saving %s.'),
                $result->minifiedCount,
                System::getReadableSize($result->bytesBefore - $result->bytesAfter),
            ));
        }

        if ($result->skippedCount > 0) {
            Message::addInfo(sprintf(
                $this->uffLang('msg_minify_skipped', '%d file(s) were already minimal and left unchanged.'),
                $result->skippedCount,
            ));
        }

        // A file left alone because it looks broken is named, with the problem, so it can be fixed.
        $broken = 0;

        foreach ($result->errors as $path => $reason) {
            if (str_starts_with($reason, MinifyService::BROKEN_PREFIX)) {
                ++$broken;
                Message::addError(sprintf(
                    $this->uffLang('msg_minify_broken', '%s was not minified because it looks broken (%s). Fix the file, then try again.'),
                    htmlspecialchars((string) $path),
                    htmlspecialchars(substr($reason, \strlen(MinifyService::BROKEN_PREFIX))),
                ));
            }
        }

        if ($result->failedCount - $broken > 0) {
            Message::addError(sprintf(
                $this->uffLang('msg_minify_some_failed', '%d file(s) could not be minified. Check var/log/file_inspector/minify.log for details.'),
                $result->failedCount - $broken,
            ));
        }

        $this->earlyRedirectUrl = $minifyUrl;
    }

    /**
     * POST fi_action=fi_convert_image — validate the selection and target format, convert each
     * file to a new sibling file (original untouched; an existing target is skipped, never
     * overwritten), then redirect back to the list.
     *
     * Deliberately not wrapped in try/catch: EntitlementDeniedException thrown by
     * ImageOptimizationService::convertFiles()'s own mustAllow() boundary must propagate up to
     * compile()'s existing catch block and render as a proper refusal, exactly like handleMinifyAction().
     */
    private function handleImageConvertAction(ImageOptimizationService $images, string $imagesUrl): void
    {
        $rawPaths     = $this->readImageSelection();
        $targetFormat = (string) ($_POST['fi_target_format'] ?? '');

        if ([] === $rawPaths) {
            Message::addInfo($this->uffLang('msg_images_no_selection', 'No files selected. Nothing was converted.'));
            $this->earlyRedirectUrl = $imagesUrl;
            return;
        }

        if (!\in_array($targetFormat, ['webp', 'avif', 'ico'], true)) {
            Message::addInfo($this->uffLang('msg_images_no_target', 'Please choose a target format.'));
            $this->earlyRedirectUrl = $imagesUrl;
            return;
        }

        ['summary' => $summary, 'invalidPaths' => $invalid] = $images->buildSelection($rawPaths, $targetFormat);

        if (0 === $summary->totalCount) {
            Message::addInfo($this->uffLang('msg_images_no_valid', 'No valid image files remained in the selection (they may already be in the target format, already gone, or outside the upload directory).'));
            $this->earlyRedirectUrl = $imagesUrl;
            return;
        }

        if ([] !== $invalid) {
            Message::addInfo(sprintf(
                $this->uffLang('msg_images_some_excluded', '%d selected item(s) were skipped (not an image, already in the target format, outside the upload directory, over the batch limit, or already gone).'),
                \count($invalid),
            ));
        }

        $operator = $this->resolveOperatorName();
        $result   = $images->convertFiles($summary, $operator);

        if ($result->convertedCount > 0) {
            Message::addConfirmation(sprintf(
                $this->uffLang('msg_images_done', '%d file(s) converted to %s.'),
                $result->convertedCount,
                strtoupper($result->targetFormat),
            ));
        }

        if ($result->skippedCount > 0) {
            Message::addInfo(sprintf(
                $this->uffLang('msg_images_skipped_collision', '%d file(s) were skipped because a file already exists at the target path.'),
                $result->skippedCount,
            ));
        }

        if ($result->failedCount > 0) {
            Message::addError(sprintf(
                $this->uffLang('msg_images_some_failed', '%d file(s) could not be converted. Check var/log/file_inspector/image_optimization.log for details.'),
                $result->failedCount,
            ));
        }

        $this->earlyRedirectUrl = $imagesUrl;
    }

    /**
     * Export & Delete — step 1: validate the selection, create a ZIP export,
     * persist it as a pending session, then render the confirmation screen.
     *
     * This request NEVER deletes anything. The actual deletion happens later in
     * handleExportDeleteConfirm(), in a separate request, only after the user
     * explicitly clicks "Delete Files Now".
     */
    private function handleExportDelete(object $container, CleanupService $cleanup, string $moduleUrl, string $scanUrl): void
    {
        $rawSelection = $this->readRawSelection();

        if ([] === $rawSelection) {
            $this->renderScanError($scanUrl, $this->uffLang('msg_no_files_selected', 'No files selected. Please select at least one file before proceeding.'));
            return;
        }

        ['summary' => $summary] = $cleanup->buildSummary($rawSelection);

        if (0 === $summary->totalCount) {
            $this->renderScanError($scanUrl, $this->uffLang('msg_no_valid_files_alt', 'No valid files found in the selection. They may have already been deleted.'));
            return;
        }

        if ($summary->totalCount > CleanupService::MAX_BATCH_SIZE) {
            $this->renderScanError(
                $scanUrl,
                sprintf(
                    $this->uffLang('msg_too_many_files', 'Too many files selected (%d). The maximum batch size is %d. Please split the selection into smaller batches.'),
                    $summary->totalCount,
                    CleanupService::MAX_BATCH_SIZE,
                ),
            );
            return;
        }

        try {
            $zipPath = $cleanup->createZip($summary);
        } catch (\RuntimeException $e) {
            $this->logInternalError($e, 'zip creation');
            $this->renderScanError($scanUrl, sprintf($this->uffLang('msg_zip_failed', 'Could not create ZIP export: %s'), $this->uffLang('msg_generic_error_detail', 'please try again or check the server logs')));
            return;
        }

        // Rebuild the selection map from the validated summary so the stored
        // manifest reflects exactly what passed validation (path => status).
        $validatedSelection = [];

        foreach ($summary->files as $file) {
            $validatedSelection[$file['path']] = $file['status'];
        }

        $mode = $this->readScanMode();

        try {
            /** @var ExportStore $store */
            $store = $container->get(ExportStore::class);
            $store->purgeStale();
            $token = $store->store(
                $zipPath,
                $validatedSelection,
                $summary->totalCount,
                $summary->totalBytes,
                $mode,
            );
        } catch (\Throwable $e) {
            @unlink($zipPath);
            $this->logInternalError($e, 'export store');
            $this->renderScanError($scanUrl, sprintf($this->uffLang('msg_export_store_failed', 'Could not store the export: %s'), $this->uffLang('msg_generic_error_detail', 'please try again or check the server logs')));
            return;
        }

        $this->Template = $this->newTemplate('be_file_inspector_export_delete');
        $this->applyNav($moduleUrl, 'module');
        $this->Template->token       = $token;
        $this->Template->count       = $summary->totalCount;
        $this->Template->bytes       = $summary->totalBytes;
        $this->Template->mode        = $mode;
        $this->Template->downloadUrl = $moduleUrl . '&fi_download=' . $token;
        $this->Template->scanUrl     = $scanUrl;
        $this->Template->csrfToken   = $this->getCsrfTokenValue();
    }

    /**
     * Export & Delete — download step: stream a pending export's archive.
     *
     * Runs on its own GET request (triggered by the confirmation screen) so the
     * download and the deletion are never coupled. The archive is preserved
     * after streaming so it remains available until the session is finalised.
     */
    private function handleExportDownload(object $container, string $token): void
    {
        try {
            /** @var ExportStore $store */
            $store   = $container->get(ExportStore::class);
            $zipPath = $store->zipPath($token);
        } catch (\Throwable) {
            $zipPath = null;
        }

        if (null === $zipPath) {
            $this->renderError($this->uffLang('msg_export_not_found', 'Export not found or it has expired. Please run Export & Delete again.'));
            return;
        }

        $this->earlyZipPath        = $zipPath;
        $this->earlyZipFilename    = 'fi_export_' . date('Ymd_His') . '.zip';
        $this->earlyZipDeleteAfter = false; // keep until the user confirms or cancels
    }

    /**
     * Export & Delete — step 2: delete the files recorded in a pending session.
     *
     * Reached only when the user explicitly clicks "Delete Files Now". The
     * selection is re-validated against the current filesystem before any
     * deletion, the pending session is discarded, and the browser is redirected
     * back to the scan results page.
     */
    private function handleExportDeleteConfirm(object $container, CleanupService $cleanup, string $scanUrl): void
    {
        $token = (string) ($_POST['fi_token'] ?? '');

        try {
            /** @var ExportStore $store */
            $store  = $container->get(ExportStore::class);
            $record = $store->load($token);
        } catch (\Throwable) {
            $store  = null;
            $record = null;
        }

        if (null === $record || [] === $record['selection']) {
            $this->renderScanError($scanUrl, $this->uffLang('msg_export_session_expired', 'The export session has expired or could not be found. No files were deleted. Please run Export & Delete again.'));
            return;
        }

        ['summary' => $summary] = $cleanup->buildSummary($record['selection']);

        if (0 === $summary->totalCount) {
            $store?->discard($token);
            Message::addInfo($this->uffLang('msg_no_valid_remained', 'No valid files remained in the selection. Nothing was deleted (files may have already been removed).'));
            $this->earlyRedirectUrl = $this->scanUrlWithMode($scanUrl, $record['mode']);
            return;
        }

        // The export was built from an older page: never delete a file that is referenced now.
        [$summary, $inUse] = $container->get(InUseGuard::class)->withoutFilesInUse($summary);
        $this->reportFilesInUse($inUse);

        if (0 === $summary->totalCount) {
            $store?->discard($token);
            $this->earlyRedirectUrl = $this->scanUrlWithMode($scanUrl, $record['mode']);
            return;
        }

        $operator = $this->resolveOperatorName();
        $result   = $cleanup->deleteFiles($summary, $operator);

        $store?->discard($token);

        if ($result->deletedCount > 0) {
            Message::addConfirmation(sprintf(
                $this->uffLang('msg_files_deleted_export', '%d file(s) (%s) moved to the recycle bin. An export ZIP was downloaded before deletion.'),
                $result->deletedCount,
                System::getReadableSize($result->totalBytesFreed),
            ));
        }

        if ($result->failedCount > 0) {
            Message::addError(sprintf(
                $this->uffLang('msg_files_delete_failed', '%d file(s) could not be deleted. Check the deletion log at var/log/file_inspector/deletions.log for details.'),
                $result->failedCount,
            ));
        }

        $this->earlyRedirectUrl = $this->scanUrlWithMode($scanUrl, $record['mode']);
    }

    /**
     * Export & Delete — abort: discard the pending session without deleting
     * anything and return to the scan results page.
     */
    private function handleExportCancel(object $container, string $scanUrl): void
    {
        $token = (string) ($_POST['fi_token'] ?? '');

        try {
            /** @var ExportStore $store */
            $store = $container->get(ExportStore::class);
            $store->discard($token);
        } catch (\Throwable) {
            // Discarding is best-effort; purgeStale() will clear any leftover later.
        }

        $mode = (string) ($_POST['fi_mode'] ?? 'normal');

        Message::addInfo($this->uffLang('msg_export_cancelled', 'Export & Delete cancelled. No files were deleted.'));
        $this->earlyRedirectUrl = $this->scanUrlWithMode($scanUrl, $mode);
    }

    // ── Recycle bin handlers ──────────────────────────────────────────────────

    /**
     * GET ?view=bin — list the recoverable files currently in the recycle bin.
     */
    private function handleBin(object $container, string $moduleUrl): void
    {
        $this->Template = $this->newTemplate('be_file_inspector_bin');

        $entries    = [];
        $totalSize  = 0;
        $totalCount = 0;

        try {
            /** @var BinStore $bin */
            $bin        = $container->get(BinStore::class);
            $totalCount = $bin->count();
            $entries    = $totalCount > 0 ? $bin->list($totalCount) : [];

            foreach ($entries as $entry) {
                $totalSize += $entry->size;
            }
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'bin list');
        }

        $this->applyNav($moduleUrl, 'bin');
        $this->Template->entries    = $entries;
        $this->Template->totalCount = $totalCount;
        $this->Template->totalSize  = $totalSize;
        $this->Template->csrfToken  = $this->getCsrfTokenValue();
    }

    /**
     * POST fi_restore — restore selected entries. If any would collide with a
     * file already at the original path (or a reused uuid), render the OS-style
     * replace/skip resolution screen instead of restoring blindly.
     */
    private function handleRestore(object $container, string $moduleUrl, string $binUrl): void
    {
        $ids = $this->readBinIds();

        if ([] === $ids) {
            Message::addError($this->uffLang('msg_bin_no_selection', 'No files selected.'));
            $this->earlyRedirectUrl = $binUrl;
            return;
        }

        try {
            /** @var BinStore $bin */
            $bin       = $container->get(BinStore::class);
            $conflicts = $bin->detectConflicts($ids);

            if ([] !== $conflicts) {
                $this->Template = $this->newTemplate('be_file_inspector_bin_conflict');
                $this->applyNav($moduleUrl, 'bin');
                $this->Template->conflicts = $conflicts;
                $this->Template->ids       = $ids;
                $this->Template->binUrl    = $binUrl;
                $this->Template->csrfToken = $this->getCsrfTokenValue();
                return;
            }

            $result = $bin->restore($ids);
            $this->flashRestoreResult($result);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'bin restore');
            Message::addError($this->uffLang('msg_restore_failed_generic', 'The restore could not be completed.'));
        }

        $this->earlyRedirectUrl = $binUrl;
    }

    /**
     * POST fi_bin_resolve — restore after the user resolved conflicts with
     * replace/skip decisions (optionally "apply to all").
     */
    private function handleBinResolve(object $container, string $binUrl): void
    {
        $ids = $this->readBinIds();

        if ([] === $ids) {
            $this->earlyRedirectUrl = $binUrl;
            return;
        }

        $applyAll  = (string) ($_POST['fi_apply_all'] ?? '');
        $decisions = [];

        if ('replace' === $applyAll || 'skip' === $applyAll) {
            foreach ($ids as $id) {
                $decisions[$id] = $applyAll;
            }
        } else {
            foreach ((array) ($_POST['fi_decision'] ?? []) as $id => $decision) {
                $id = (int) $id;

                if ($id > 0 && \in_array($decision, ['replace', 'skip'], true)) {
                    $decisions[$id] = (string) $decision;
                }
            }
        }

        try {
            /** @var BinStore $bin */
            $bin    = $container->get(BinStore::class);
            $result = $bin->restore($ids, $decisions, $this->resolveOperatorName());
            $this->flashRestoreResult($result);
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'bin resolve');
            Message::addError($this->uffLang('msg_restore_failed_generic', 'The restore could not be completed.'));
        }

        $this->earlyRedirectUrl = $binUrl;
    }

    /**
     * POST fi_bin_delete — permanently remove selected entries from the bin.
     */
    private function handleBinDelete(object $container, string $binUrl): void
    {
        $ids = $this->readBinIds();

        if ([] === $ids) {
            Message::addError($this->uffLang('msg_bin_no_selection', 'No files selected.'));
            $this->earlyRedirectUrl = $binUrl;
            return;
        }

        try {
            /** @var BinStore $bin */
            $bin     = $container->get(BinStore::class);
            $removed = $bin->purge($ids);
            Message::addConfirmation(sprintf($this->uffLang('msg_bin_deleted', '%d file(s) permanently deleted from the bin.'), $removed));
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'bin delete');
            Message::addError($this->uffLang('msg_bin_delete_failed', 'The files could not be removed from the bin.'));
        }

        $this->earlyRedirectUrl = $binUrl;
    }

    /**
     * POST fi_bin_empty — permanently remove every entry from the bin.
     */
    private function handleBinEmpty(object $container, string $binUrl): void
    {
        try {
            /** @var BinStore $bin */
            $bin     = $container->get(BinStore::class);
            $removed = $bin->emptyBin();
            Message::addConfirmation(sprintf($this->uffLang('msg_bin_emptied', 'Bin emptied — %d file(s) permanently deleted.'), $removed));
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'bin empty');
            Message::addError($this->uffLang('msg_bin_delete_failed', 'The files could not be removed from the bin.'));
        }

        $this->earlyRedirectUrl = $binUrl;
    }

    /**
     * Turn a {@see \Vtinnovations\FileInspector\Dto\RestoreResult} into flash messages.
     */
    private function flashRestoreResult(\Vtinnovations\FileInspector\Dto\RestoreResult $result): void
    {
        if ($result->restoredCount > 0) {
            Message::addConfirmation(sprintf($this->uffLang('msg_restore_done', '%d file(s) restored.'), $result->restoredCount));
        }

        if ($result->skippedCount > 0) {
            Message::addInfo(sprintf($this->uffLang('msg_restore_skipped', '%d file(s) skipped.'), $result->skippedCount));
        }

        if ($result->failedCount > 0) {
            Message::addError(sprintf($this->uffLang('msg_restore_failed', '%d file(s) could not be restored.'), $result->failedCount));
        }
    }

    /**
     * Parse the fi_bin_ids POST field into a de-duplicated list of positive ids.
     *
     * NOTE: PHP's max_input_vars (default 1000) silently truncates the array
     * when more than ~999 checkboxes are submitted. This affects both the
     * synchronous form and the AJAX start handlers. If max_input_vars is low,
     * users selecting all 1 600+ files will only process the first ~999.
     * Raising max_input_vars in php.ini (e.g. to 5000) fixes this; an
     * alternative would be sending IDs as a single JSON parameter in the
     * AJAX path. See readRawSelection() for the same caveat on the scan page.
     *
     * @return list<int>
     */
    private function readBinIds(): array
    {
        $raw = $_POST['fi_bin_ids'] ?? [];

        if (!\is_array($raw)) {
            $raw = [$raw];
        }

        $ids = [];

        foreach ($raw as $value) {
            $id = (int) $value;

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    // ── File Usage Explorer handler ───────────────────────────────────────────

    /**
     * GET ?view=usage[&file=PATH][&scan=ID][&q=TERM] — File Usage Explorer.
     *
     * Reuses the most recent (or an explicitly requested) saved scan and its
     * stored evidence to show where a file is used. No scanning is performed.
     *
     *   • No file selected → render a search box + a list of matching/recent files.
     *   • file= selected   → render the full usage report for that file.
     */
    private function handleUsageExplorer(object $container, string $moduleUrl, string $usageUrl, string $scanUrl): void
    {
        $this->Template = $this->newTemplate('be_file_inspector_usage');
        $this->applyNav($moduleUrl, 'usage');
        $this->Template->scanUrl   = $scanUrl;
        $this->Template->hasScan   = false;
        $this->Template->report    = null;
        $this->Template->results   = [];
        $this->Template->query     = '';
        $this->Template->truncated = false;

        // The usage report contains translated, plain-language strings; the
        // template loads this file too, but load it early for safety.
        System::loadLanguageFile('be_file_inspector');

        try {
            /** @var FileUsageExplorer $explorer */
            $explorer = $container->get(FileUsageExplorer::class);
        } catch (\Throwable) {
            return;
        }

        $requestedScan = (int) ($_GET['scan'] ?? 0);

        // Read the raw path from $_GET (not Input::get) so Contao's input
        // encoding cannot mangle slashes/dots before the exact path match.
        $file = str_replace("\0", '', (string) ($_GET['file'] ?? ''));

        if ('' !== $file) {
            // Single-file view: resolve just the scan id (cheap, DB-only) and
            // load only this file's evidence, avoiding a full-report decode.
            $scanId = $requestedScan > 0 ? $requestedScan : $explorer->latestScanId();

            if (null !== $scanId) {
                $this->Template->hasScan = true;
                $this->Template->scanId  = $scanId;

                $usageReport = $explorer->buildReportForFile($scanId, $file);

                if (null !== $usageReport) {
                    $this->Template->report = $usageReport;
                    return;
                }

                // Requested file is not in this scan — fall through to search,
                // pre-filling the query so the operator can locate a similar file.
                Message::addInfo($this->uffLang('msg_usage_file_not_found', 'That file was not found in the latest scan results.'));
            }
        }

        $latest = $explorer->resolveReport($requestedScan > 0 ? $requestedScan : null);

        if (null === $latest) {
            // No scan data exists yet — the template shows "run a scan first".
            return;
        }

        [$scanId, $report] = $latest;

        $this->Template->hasScan = true;
        $this->Template->scanId  = $scanId;

        $query = trim((string) ($_GET['q'] ?? ''));

        $this->Template->query     = $query;
        $result                    = $explorer->searchFiles($report, $query, 200);
        $this->Template->results   = $result['files'];
        $this->Template->truncated = $result['truncated'];
    }

    /**
     * GET ?view=minify — list every .css/.js file under the upload directory, regardless of
     * whether the unused-file scan considers it referenced.
     */
    private function handleMinify(object $container, string $moduleUrl, string $minifyUrl): void
    {
        $this->Template = $this->newTemplate('be_file_inspector_minify');
        $this->applyNav($moduleUrl, 'minify');
        $this->Template->minifyUrl = $minifyUrl;
        $this->Template->files     = [];
        $this->Template->csrfToken = $this->getCsrfTokenValue();

        System::loadLanguageFile('be_file_inspector');

        try {
            /** @var MinifyService $minify */
            $minify = $container->get(MinifyService::class);

            /** @var list<MinifiableFile> */
            $this->Template->files = $minify->listFiles();
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'minify list');
        }
    }

    /**
     * GET ?view=images — list every convertible image file under the upload directory, along with
     * which target formats this server can actually produce.
     */
    private function handleImages(object $container, string $moduleUrl, string $imagesUrl): void
    {
        $this->Template = $this->newTemplate('be_file_inspector_images');
        $this->applyNav($moduleUrl, 'images');
        $this->Template->imagesUrl = $imagesUrl;
        $this->Template->files     = [];
        $this->Template->csrfToken = $this->getCsrfTokenValue();

        System::loadLanguageFile('be_file_inspector');

        try {
            /** @var ImageOptimizationService $images */
            $images       = $container->get(ImageOptimizationService::class);
            $capabilities = $images->capabilities();

            /** @var list<ConvertibleImage> */
            $this->Template->files = $images->listFiles();

            // Reason text for a disabled format/row is looked up from the language file by the
            // template, not authored here — capability detection is not the place for display copy.
            // supports() rather than supportsWebp()/supportsAvif() directly: either engine producing
            // the format is enough to enable it, matching what convertFiles() actually gates on.
            $this->Template->webpSupported      = $capabilities->supports('webp');
            $this->Template->avifSupported      = $capabilities->supports('avif');
            $this->Template->svgSourceSupported = $capabilities->supportsSvgSource();
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'images list');
        }
    }

    // ── Ignore-rules settings handlers ───────────────────────────────────────

    private function handleSettings(object $container, string $moduleUrl, string $settingsUrl): void
    {
        /** @var SettingsStore $store */
        $store    = $container->get(SettingsStore::class);
        $settings = $store->load();
        $defaults = $store->defaults();

        $this->Template = $this->newTemplate('be_file_inspector_settings');
        $this->applyNav($moduleUrl, 'settings');
        $this->Template->settings        = $settings;
        $this->Template->defaults        = $defaults;
        $this->Template->hasCustom       = $store->hasCustomSettings();
        $this->Template->csrfToken       = $this->getCsrfTokenValue();
    }

    private function handleSettingsSave(object $container, string $settingsUrl): void
    {
        $rawFolders    = $_POST['fi_folders'] ?? [];
        $rawExtensions = $_POST['fi_extensions'] ?? [];

        // Normalise the way IgnoreRules matches, so "files/Archive/" is saved as "Archive" and ".PHP" as "php".
        $uploadPath = (string) $container->getParameter('contao.upload_path');
        $folders    = $this->normaliseSettingsList(array_map(
            static fn (mixed $f): string => IgnoreRules::normaliseFolderRule((string) $f, $uploadPath),
            \is_array($rawFolders) ? $rawFolders : [],
        ));
        $extensions = $this->normaliseSettingsList(array_map(
            static fn (mixed $e): string => IgnoreRules::normaliseExtensionRule((string) $e),
            \is_array($rawExtensions) ? $rawExtensions : [],
        ));

        $errors = [];

        foreach ($folders as $entry) {
            $err = $this->validateFolderEntry($entry);
            if (null !== $err) {
                $errors[] = '"' . $entry . '": ' . $err;
            }
        }

        foreach ($extensions as $entry) {
            $err = $this->validateExtensionEntry($entry);
            if (null !== $err) {
                $errors[] = '"' . $entry . '": ' . $err;
            }
        }

        if ([] !== $errors) {
            foreach ($errors as $err) {
                Message::addError(htmlspecialchars($err));
            }
            $this->earlyRedirectUrl = $settingsUrl;
            return;
        }

        try {
            /** @var SettingsStore $store */
            $store = $container->get(SettingsStore::class);
            $store->save([
                'ignoredFolders'    => $folders,
                'ignoredExtensions' => $extensions,
            ]);
            Message::addConfirmation($this->uffLang('msg_ignore_saved', 'Ignore rules saved successfully.'));
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'settings save');
            Message::addError(sprintf($this->uffLang('msg_settings_save_failed', 'Could not save settings: %s'), $this->uffLang('msg_generic_error_detail', 'please try again or check the server logs')));
        }

        $this->earlyRedirectUrl = $settingsUrl;
    }

    private function handleSettingsReset(object $container, string $settingsUrl): void
    {
        try {
            /** @var SettingsStore $store */
            $store = $container->get(SettingsStore::class);
            $store->reset();
            Message::addConfirmation($this->uffLang('msg_settings_reset', 'Settings reset to defaults.'));
        } catch (\Throwable $e) {
            $this->logInternalError($e, 'settings reset');
            Message::addError(sprintf($this->uffLang('msg_settings_reset_failed', 'Could not reset settings: %s'), $this->uffLang('msg_generic_error_detail', 'please try again or check the server logs')));
        }

        $this->earlyRedirectUrl = $settingsUrl;
    }

    // ── Validation helpers ────────────────────────────────────────────────────

    /** @return string[] */
    private function normaliseSettingsList(array $raw): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $v): string => trim((string) $v), $raw),
            static fn (string $v): bool => '' !== $v,
        )));
    }

    private function validateFolderEntry(string $entry): ?string
    {
        return match (IgnoreRules::folderRuleError($entry)) {
            null           => null,
            'traversal'    => $this->uffLang('val_path_traversal', 'Path traversal not allowed'),
            'too_long'     => sprintf($this->uffLang('val_folder_too_long', 'Too long (max %d characters)'), IgnoreRules::MAX_FOLDER_LENGTH),
            'invalid_char' => $this->uffLang('val_control_char', 'Invalid character (control character)'),
            default        => $this->uffLang('val_folder_empty', 'Folder cannot be empty'),
        };
    }

    private function validateExtensionEntry(string $entry): ?string
    {
        return match (IgnoreRules::extensionRuleError($entry)) {
            null           => null,
            'empty'        => $this->uffLang('val_ext_empty', 'Extension cannot be empty'),
            'too_long'     => sprintf($this->uffLang('val_ext_too_long', 'Too long (max %d characters)'), IgnoreRules::MAX_EXTENSION_LENGTH),
            default        => $this->uffLang('val_ext_chars', 'Invalid characters — allowed: letters, digits, -, _, *, ?, [ ] and dots between parts (e.g. tar.gz)'),
        };
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Build a ScanMetadata snapshot from the active container configuration.
     * The snapshot is stored alongside the scan so historical records can be
     * understood even if the configuration has since changed.
     */
    private function buildMetadata(
        object $container,
        ScanMode $mode,
        \DateTimeImmutable $startedAt,
    ): ScanMetadata {
        try {
            /** @var IgnoreRules $ignoreRules */
            $ignoreRules = $container->get(IgnoreRules::class);
            /** @var SourceFileIterator $sourceIter */
            $sourceIter  = $container->get(SourceFileIterator::class);

            return new ScanMetadata(
                $mode,
                $ignoreRules->ignoredFolderSuffixes(),
                $ignoreRules->ignoredExtensions(),
                ScanMode::Deep === $mode ? $sourceIter->getMaxSourceFileSizeBytes() : 0,
                $startedAt,
            );
        } catch (\Throwable) {
            return new ScanMetadata($mode, [], [], 0, $startedAt);
        }
    }

    /**
     * NOTE: PHP's max_input_vars (default 1000) silently truncates the
     * fi_sel array when more than ~999 checkboxes are submitted. This
     * affects both the synchronous form and the AJAX delete_start handler.
     * Raising max_input_vars in php.ini (e.g. to 5000) resolves the cap.
     * See also readBinIds() for the same caveat on the bin restore page.
     *
     * @return array<string, string>
     */
    private function readRawSelection(): array
    {
        $raw = $_POST['fi_sel'] ?? null;
        return \is_array($raw) ? $raw : [];
    }

    /** @return list<string> */
    private function readMinifySelection(): array
    {
        $raw = $_POST['fi_minify_sel'] ?? [];

        if (!\is_array($raw)) {
            $raw = [$raw];
        }

        return array_values(array_unique(array_map('strval', $raw)));
    }

    /** @return list<string> */
    private function readImageSelection(): array
    {
        $raw = $_POST['fi_images_sel'] ?? [];

        if (!\is_array($raw)) {
            $raw = [$raw];
        }

        return array_values(array_unique(array_map('strval', $raw)));
    }

    private function isPost(): bool
    {
        return 'POST' === ($_SERVER['REQUEST_METHOD'] ?? '');
    }

    /** Read and normalise the scan mode submitted alongside a results-page action. */
    private function readScanMode(): string
    {
        $mode = (string) ($_POST['fi_mode'] ?? '');
        return (ScanMode::tryFrom($mode) ?? ScanMode::Normal)->value;
    }

    /** Build a "re-run scan" URL that preserves the originating scan mode. */
    private function scanUrlWithMode(string $scanUrl, string $mode): string
    {
        $mode = (ScanMode::tryFrom($mode) ?? ScanMode::Normal)->value;
        return $scanUrl . '&mode=' . $mode;
    }

    private function getCsrfTokenValue(): string
    {
        $container = System::getContainer();
        /** @var \Contao\CoreBundle\Csrf\ContaoCsrfTokenManager $manager */
        $manager = $container->get('contao.csrf.token_manager');
        return $manager->getDefaultTokenValue();
    }

    /**
     * Every page of this module creates its own BackendTemplate instance — a fresh object each
     * time, so a property set on an earlier one (like fontBaseUrl below) does not carry over. This
     * is the single place that constructs one, so every page's shared be_file_inspector_styles
     * include resolves its self-hosted fonts the same way, without each of the eight call sites
     * having to remember to set it themselves.
     */
    private function newTemplate(string $name): BackendTemplate
    {
        $template               = new BackendTemplate($name);
        $template->fontBaseUrl  = $this->resolveFontBaseUrl();

        return $template;
    }

    /**
     * Where this bundle's public/fonts/ directory is published under the install's web root.
     *
     * "fileinspector" is the asset directory name Symfony's asset-install derives from the
     * bundle class name (Vtinnovations\FileInspector\FileInspector — lowercased, no
     * "Bundle" suffix to strip). It requires the standard `contao:install-web-dir` / assets-install
     * step that every Contao deployment already runs; if the fonts are not published there is
     * nothing to break, since every @font-face declaration falls back to a system stack.
     */
    private function resolveFontBaseUrl(): string
    {
        if (null !== $this->fontBaseUrl) {
            return $this->fontBaseUrl;
        }

        try {
            $request  = System::getContainer()->get('request_stack')->getCurrentRequest();
            $basePath = null !== $request ? $request->getBasePath() : '';
        } catch (\Throwable) {
            $basePath = '';
        }

        return $this->fontBaseUrl = $basePath . '/bundles/fileinspector/fonts/';
    }

    private function isValidRequestToken(): bool
    {
        try {
            $container = System::getContainer();
            /** @var \Contao\CoreBundle\Csrf\ContaoCsrfTokenManager $manager */
            $manager   = $container->get('contao.csrf.token_manager');
            $tokenName = (string) $container->getParameter('contao.csrf_token_name');
            $token     = new CsrfToken($tokenName, (string) ($_POST['REQUEST_TOKEN'] ?? ''));
            return $manager->isTokenValid($token);
        } catch (\Throwable) {
            return false;
        }
    }

    private function resolveOperatorName(): string
    {
        try {
            $user = BackendUser::getInstance();
            return $user->username ?? 'unknown';
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    /**
     * Best-effort server-side logging for an internal exception whose raw
     * message must never reach the browser (item #10: friendly messages
     * only, no stack traces/internals exposed to the operator).
     */
    private function logInternalError(\Throwable $e, string $context): void
    {
        try {
            $logger = System::getContainer()->get(\Psr\Log\LoggerInterface::class);
            $logger->error(\sprintf('File Inspector: %s failed: %s', $context, $e->getMessage()), ['exception' => $e]);
        } catch (\Throwable) {
            // No logger available — nothing more we can safely do without
            // exposing internals to the user.
        }
    }

    private function renderError(string $message): void
    {
        $this->Template->hasRun      = false;
        $this->Template->report      = null;
        $this->Template->inlineError = $message;
    }

    private function renderScanError(string $scanUrl, string $message): void
    {
        Message::addError($message);
        $this->earlyRedirectUrl = $scanUrl;
    }
}
