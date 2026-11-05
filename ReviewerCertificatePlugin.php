<?php

/**
 * @file plugins/generic/reviewerCertificate/ReviewerCertificatePlugin.php
 *
 * Copyright (c) 2026 Abdul Hadi Mohammed Alaidi
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerCertificatePlugin
 *
 * @brief Plugin to generate appreciation certificates for reviewers
 *        who have completed their review assignments.
 */

namespace APP\plugins\generic\reviewerCertificate;

use APP\core\Application;
use APP\facades\Repo;
use APP\template\TemplateManager;
use Illuminate\Support\Facades\Mail;
use PKP\core\JSONMessage;
use PKP\core\PKPApplication;
use PKP\facades\Locale;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\linkAction\request\RemoteActionConfirmationModal;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\plugins\PluginRegistry;
use PKP\security\Role;
use PKP\userGroup\UserGroup;

class ReviewerCertificatePlugin extends GenericPlugin
{
    public function register($category, $path, $mainContextId = null): bool
    {
        if (!parent::register($category, $path, $mainContextId)) {
            return false;
        }

        $this->addLocaleData();

        require_once __DIR__ . '/classes/ReviewerCertificateDAO.php';
        require_once __DIR__ . '/classes/ReviewerCertificateTemplateDAO.php';
        \PKP\db\DAORegistry::registerDAO('ReviewerCertificateDAO', new \APP\plugins\generic\reviewerCertificate\classes\ReviewerCertificateDAO());
        \PKP\db\DAORegistry::registerDAO('ReviewerCertificateTemplateDAO', new \APP\plugins\generic\reviewerCertificate\classes\ReviewerCertificateTemplateDAO());

        if ($this->getEnabled($mainContextId)) {
            // Some OJS installs do not autoload sibling plugin classes;
            // load them explicitly so the plugin is self-contained.
            if (!class_exists(ReviewerCertificateGatewayPlugin::class, false)) {
                require_once __DIR__ . '/ReviewerCertificateGatewayPlugin.php';
            }

            PluginRegistry::register(
                'gateways',
                new ReviewerCertificateGatewayPlugin($this),
                $this->getPluginPath()
            );

            Hook::add('ThankReviewerForm::thankReviewer', $this->sendCertificateEmail(...));
            Hook::add('Templates::Reviewer::Review::Step3', $this->addCertificateLinkToReviewStep(...));
            Hook::add('TemplateManager::display', $this->addCertificatesMenuItem(...));
            Hook::add('LoadHandler', $this->setupListHandler(...));

            // Audit F-4: propagate deletion of source records to the derived certificate
            // rows, static public files and cert_saved_url_ settings. Hook names verified
            // against OJS 3.5 core (submission/Repository.php, reviewAssignment/Repository.php,
            // user/Repository.php).
            Hook::add('Submission::delete', $this->deleteCertsForSubmission(...));
            Hook::add('ReviewAssignment::delete', $this->deleteCertsForReviewAssignment(...));
            Hook::add('User::delete', $this->deleteCertsForUser(...));
            Hook::add('UserAction::mergeUsers', $this->revokeCertsForMergedUser(...));
        }

        return true;
    }

    /**
     * Hook callback: generate the certificate file, save it, and email the reviewer.
     *
     * @param array  $args  [$submission, $reviewAssignment, $mailable]
     */
    public function sendCertificateEmail(string $hookName, array $args): bool
    {
        [$submission, $reviewAssignment] = $args;

        $request = Application::get()->getRequest();
        $contextDao = Application::getContextDAO();
        $context = $contextDao->getById($submission->getData('contextId'));

        $reviewer = Repo::user()->get($reviewAssignment->getReviewerId());
        if (!$reviewer) {
            return false;
        }

        // Freeze the certificate snapshot into the DB before rendering.
        // freeze() is idempotent — returns the existing row if already frozen.
        require_once __DIR__ . '/classes/CertificateGenerator.php';
        $templateDao = \PKP\db\DAORegistry::getDAO('ReviewerCertificateTemplateDAO');
        $template = $templateDao->getDefault((int) $context->getId());
        $generator = new \APP\plugins\generic\reviewerCertificate\classes\CertificateGenerator();
        $cert = $generator->freeze($this, $request, $reviewAssignment, $context, $template);

        // Generate and save the static certificate HTML; get its direct URL.
        // This always runs so the certificate stays available on the reviewer
        // dashboard and the My Certificates page even when email is disabled.
        $savedUrl = $this->generateAndSaveCertificate($request, $reviewAssignment, $context);

        // Optional: skip the notification email entirely (certificate is still
        // generated/saved above). Defaults to sending when never configured.
        $sendEmail = $this->getSetting($context->getId(), 'sendEmail');
        if ($sendEmail !== null && $sendEmail !== '' && (string) $sendEmail !== '1') {
            return false;
        }

        // Fall back to the live gateway URL (requires login) if saving failed
        $certificateUrl = $savedUrl ?: $request->getDispatcher()->url(
            $request,
            PKPApplication::ROUTE_PAGE,
            null,
            'gateway',
            'plugin',
            ['ReviewerCertificateGatewayPlugin', 'generate'],
            ['reviewId' => $reviewAssignment->getId()]
        );

        // Build email
        $fromEmail = $context->getData('contactEmail') ?: '';
        $fromName = $context->getData('contactName') ?: $context->getLocalizedData('name');

        $locale = Locale::getLocale();
        $rtlLocales = ['ar', 'fa', 'he', 'ur', 'ckb', 'ps'];
        $isRtl = in_array(substr($locale, 0, 2), $rtlLocales);
        $dir = $isRtl ? 'rtl' : 'ltr';
        $align = $isRtl ? 'right' : 'left';

        $label = __('plugins.generic.reviewerCertificate.email.certificateLabel');
        $notice = __('plugins.generic.reviewerCertificate.email.certificateNotice');
        $subject = __('plugins.generic.reviewerCertificate.email.certificateSubject');

        // Central page listing all of the reviewer's certificates
        $listUrl = $request->getDispatcher()->url(
            $request,
            PKPApplication::ROUTE_PAGE,
            null,
            'gateway',
            'plugin',
            ['ReviewerCertificateGatewayPlugin', 'list']
        );
        $listLabel = __('plugins.generic.reviewerCertificate.certificate.viewAllLink');

        $htmlBody =
            '<!DOCTYPE html>'
            . '<html dir="' . $dir . '">'
            . '<head><meta charset="UTF-8"></head>'
            . '<body style="font-family:Arial,sans-serif;font-size:14px;color:#333;'
            . 'text-align:' . $align . ';direction:' . $dir . ';">'
            . '<p>' . htmlspecialchars($reviewer->getFullName()) . ',</p>'
            . '<p>' . $notice . '</p>'
            . '<p>'
            . '<a href="' . htmlspecialchars($certificateUrl) . '" '
            . 'style="display:inline-block;padding:10px 20px;background:#2d6a9f;color:#fff;'
            . 'text-decoration:none;border-radius:4px;font-weight:bold;">'
            . $label
            . '</a>'
            . '</p>'
            . '<p style="color:#888;font-size:12px;">' . htmlspecialchars($certificateUrl) . '</p>'
            . '<p style="margin-top:1.4rem;font-size:13px;">'
            . '<a href="' . htmlspecialchars($listUrl) . '" '
            . 'style="color:#2d6a9f;text-decoration:underline;">'
            . htmlspecialchars($listLabel)
            . '</a>'
            . '</p>'
            . '</body></html>';

        try {
            Mail::send(
                ['html' => $htmlBody],
                [],
                function ($message) use ($reviewer, $subject, $fromEmail, $fromName) {
                    $message->to($reviewer->getEmail(), $reviewer->getFullName());
                    $message->subject($subject);
                    if ($fromEmail) {
                        $message->from($fromEmail, $fromName);
                    }
                }
            );
        } catch (\Exception $e) {
            error_log('[ReviewerCertificate] Failed to send certificate email: ' . $e->getMessage());
        }

        return false;
    }

    /**
     * Render the certificate template to a string, write it to the user's
     * public files directory, and return the public URL.
     *
     * Returns null if the file could not be saved.
     * Public so the gateway plugin can call it to regenerate on-demand.
     */
    /**
     * Per-element visibility toggle keys. Defined here (always-loaded plugin
     * class) so the gateway and save paths can reference it without depending
     * on the lazily-required settings form. Each maps to a "show…" checkbox
     * and a {if $show…} guard in certificate.tpl.
     */
    public static function elementToggleKeys(): array
    {
        return [
            'showLogo',
            'showJournalName',
            'showDividers',
            'showHeading',
            'showSubheading',
            'showPresentedTo',
            'showReviewerName',
            'showBody',
            'showDateLine',
            'showSignatureSection',
            'showDateBlock',
        ];
    }

    /**
     * Elements that can be freely repositioned by dragging in the live preview.
     * Their offsets are stored together as one JSON map (setting "elementOffsets")
     * rather than a pair of settings each, and applied as a translate() transform.
     */
    public static function elementOffsetKeys(): array
    {
        return [
            'logo',
            'journalName',
            'heading',
            'subheading',
            'presentedTo',
            'reviewerName',
            'reviewerAffiliation',
            'body',
            'dateLine',
        ];
    }

    /**
     * Normalize a raw elementOffsets value (JSON string or array) into a
     * complete [key => ['x'=>int,'y'=>int]] map with every known key present
     * and each offset clamped to ±400. Unknown keys are dropped.
     */
    public static function normalizeElementOffsets($raw): array
    {
        $data = is_array($raw)
            ? $raw
            : (is_string($raw) && $raw !== '' ? json_decode($raw, true) : []);
        if (!is_array($data)) {
            $data = [];
        }
        $clamp = fn ($v) => max(-400, min(400, (int) $v));
        $out = [];
        foreach (self::elementOffsetKeys() as $key) {
            $out[$key] = [
                'x' => isset($data[$key]['x']) ? $clamp($data[$key]['x']) : 0,
                'y' => isset($data[$key]['y']) ? $clamp($data[$key]['y']) : 0,
            ];
        }
        return $out;
    }

    /**
     * Text elements whose font size can be overridden per template. Stored
     * together as one JSON map (setting "elementFontSizes"); a value of 0 means
     * "use the template's built-in size". journalName/editorName are excluded —
     * they have their own dedicated font-size settings.
     */
    public static function elementFontSizeKeys(): array
    {
        return [
            'heading',
            'subheading',
            'presentedTo',
            'reviewerName',
            'reviewerAffiliation',
            'body',
            'dateLine',
        ];
    }

    /**
     * Normalize a raw elementFontSizes value (JSON string or array) into a
     * complete [key => int] map. 0 = use default; any other value is clamped
     * to 8–72 px. Unknown keys are dropped.
     */
    public static function normalizeElementFontSizes($raw): array
    {
        $data = is_array($raw)
            ? $raw
            : (is_string($raw) && $raw !== '' ? json_decode($raw, true) : []);
        if (!is_array($data)) {
            $data = [];
        }
        $out = [];
        foreach (self::elementFontSizeKeys() as $key) {
            $v = isset($data[$key]) ? (int) $data[$key] : 0;
            $out[$key] = $v > 0 ? max(8, min(72, $v)) : 0;
        }
        return $out;
    }

    /**
     * Localized free-text override fields. Each lets the admin replace a
     * fixed label/string on the certificate; left blank, the certificate
     * falls back to the built-in translation (or live data, for the journal
     * name). Multilingual, like editorName/editorTitle/certificateBody.
     */
    public static function textOverrideKeys(): array
    {
        return [
            'journalNameText',
            'headingText',
            'subheadingText',
            'presentedToText',
            'completedOnText',
            'dateLabelText',
        ];
    }

    public function generateAndSaveCertificate($request, $reviewAssignment, $context): ?string
    {
        $reviewer = Repo::user()->get($reviewAssignment->getReviewerId());
        if (!$reviewer) {
            return null;
        }

        $contextId = $context->getId();
        $reviewId = $reviewAssignment->getId();

        // Load the frozen certificate from the DB, or freeze it now if missing.
        require_once __DIR__ . '/classes/CertificateGenerator.php';
        $certDao = \PKP\db\DAORegistry::getDAO('ReviewerCertificateDAO');
        $cert = $certDao->getByReviewId((int) $reviewId);
        if (!$cert) {
            $templateDao = \PKP\db\DAORegistry::getDAO('ReviewerCertificateTemplateDAO');
            $template = $templateDao->getDefault((int) $contextId);
            $generator = new \APP\plugins\generic\reviewerCertificate\classes\CertificateGenerator();
            $cert = $generator->freeze($this, $request, $reviewAssignment, $context, $template);
        } else {
            $generator = new \APP\plugins\generic\reviewerCertificate\classes\CertificateGenerator();
        }

        // Render from the frozen snapshot — no live settings resolution here.
        try {
            $html = $generator->renderFromCertificate($this, $request, $cert);
        } catch (\Exception $e) {
            error_log('[ReviewerCertificate] Template render failed: ' . $e->getMessage());
            return null;
        }

        // Build user-specific directory: public/site/images/{username}/
        $safeUsername = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $reviewer->getUsername());
        $userDir = 'public/site/images/' . $safeUsername;

        // Ensure the directory exists
        if (!is_dir($userDir)) {
            if (!mkdir($userDir, 0755, true) && !is_dir($userDir)) {
                error_log('[ReviewerCertificate] Could not create user certificate directory: ' . $userDir);
                return null;
            }
        }

        // Tokenized public filename (audit F-1): the random certificate code replaces the
        // sequential reviewId as the only guessable component of the no-login URL. The
        // legacy sequential name is no longer written.
        $certCode = ($cert && $cert->getCertificateCode())
            ? (string) $cert->getCertificateCode()
            : (string) $reviewId;
        $filename = 'reviewer_cert_' . $certCode . '.html';
        $filePath = $userDir . '/' . $filename;

        if (file_put_contents($filePath, $html) === false) {
            error_log('[ReviewerCertificate] Could not write certificate file: ' . $filePath);
            return null;
        }

        // Audit F-1/F-4: remove the legacy sequential-id file (if any) so the old
        // guessable URL stops resolving once the tokenized filename is in place.
        $legacyPath = $userDir . '/reviewer_cert_' . $reviewId . '.html';
        if ($legacyPath !== $filePath && is_file($legacyPath)) {
            @unlink($legacyPath);
        }

        $url = $request->getBaseUrl() . '/' . $filePath;

        // Remember the saved URL so other parts of the plugin can reference it
        $this->updateSetting($contextId, 'cert_saved_url_' . $reviewId, $url);

        return $url;
    }

    /**
     * Resolve a (possibly) multilingual plugin setting to a single string.
     *
     * Settings written through the settings form are stored as
     * [localeKey => value] arrays. This picks the value for $locale,
     * then the context's primary locale, then the first non-empty value,
     * and finally $default. Plain scalar values (legacy data written
     * before multilingual support) are returned as-is.
     *
     * @param ?int    $contextId Context ID
     * @param string  $name      Setting name
     * @param ?string $locale    Preferred locale (defaults to current UI locale)
     * @param string  $default   Value used when nothing else is available
     */
    public function getLocalizedSetting($contextId, string $name, ?string $locale = null, string $default = ''): string
    {
        $value = $this->getSetting($contextId, $name);
        $locale = $locale ?: Locale::getLocale();

        if (is_array($value)) {
            if (isset($value[$locale]) && $value[$locale] !== '') {
                return $value[$locale];
            }

            $context = Application::getContextDAO()->getById($contextId);
            $primary = $context ? $context->getPrimaryLocale() : null;
            if ($primary && isset($value[$primary]) && $value[$primary] !== '') {
                return $value[$primary];
            }

            foreach ($value as $localized) {
                if (is_string($localized) && $localized !== '') {
                    return $localized;
                }
            }

            return $default;
        }

        return ($value !== null && $value !== '') ? (string) $value : $default;
    }

    /**
     * Whether the active UI locale is written right-to-left.
     */
    private function _isRtlLocale(): bool
    {
        $rtlLocales = ['ar', 'fa', 'he', 'ur', 'ckb', 'ps'];
        return in_array(substr(Locale::getLocale(), 0, 2), $rtlLocales);
    }

    /**
     * Format a date string using the selected format or locale-based IntlDateFormatter.
     */
    private function _formatDate(string $dateStr, string $locale, string $format = 'long', string $dateLocale = ''): string
    {
        $timestamp = strtotime($dateStr);
        if (!$timestamp) {
            return $dateStr;
        }

        $effectiveLocale = ($dateLocale !== '') ? $dateLocale : $locale;

        $intlMap = [
            'long' => \IntlDateFormatter::LONG,
            'medium' => \IntlDateFormatter::MEDIUM,
            'short' => \IntlDateFormatter::SHORT,
        ];

        if (isset($intlMap[$format])) {
            if (class_exists('\IntlDateFormatter')) {
                $fmt = new \IntlDateFormatter(
                    $effectiveLocale,
                    $intlMap[$format],
                    \IntlDateFormatter::NONE,
                    null,
                    \IntlDateFormatter::GREGORIAN
                );
                $result = $fmt->format($timestamp);
                if ($result !== false) {
                    return $result;
                }
            }
            return date('F d, Y', $timestamp);
        }

        $phpMap = [
            'd-m-Y' => 'd-m-Y',
            'd/m/Y' => 'd/m/Y',
            'm/d/Y' => 'm/d/Y',
            'Y-m-d' => 'Y-m-d',
            'Y/m/d' => 'Y/m/d',
            'd.m.Y' => 'd.m.Y',
            'Y.m.d' => 'Y.m.d',
            'd F Y' => 'd F Y',
            'F d, Y' => 'F d, Y',
            'j F Y' => 'j F Y',
            'd M Y' => 'd M Y',
            'M d, Y' => 'M d, Y',
        ];

        if (isset($phpMap[$format])) {
            if (class_exists('\IntlDateFormatter') && in_array($format, ['d F Y', 'F d, Y', 'j F Y', 'd M Y', 'M d, Y'])) {
                $pattern = $format;
                $fmt = new \IntlDateFormatter(
                    $effectiveLocale,
                    \IntlDateFormatter::NONE,
                    \IntlDateFormatter::NONE,
                    null,
                    \IntlDateFormatter::GREGORIAN,
                    $pattern
                );
                $result = $fmt->format($timestamp);
                if ($result !== false) {
                    return $result;
                }
            }
            return date($format, $timestamp);
        }

        return date('F d, Y', $timestamp);
    }

    /**
     * Template hook: inject a "Download Certificate" button on the reviewer's
     * completed review step page (Templates::Reviewer::Review::Step3).
     */
    public function addCertificateLinkToReviewStep(string $hookName, array $args): bool
    {
        /** @var \APP\template\TemplateManager $templateMgr */
        [$templateMgr, &$output] = $args;

        $reviewAssignment = $templateMgr->getTemplateVars('reviewAssignment');
        if (!$reviewAssignment || !$reviewAssignment->getDateCompleted()) {
            return false;
        }

        $request = Application::get()->getRequest();
        $context = $request->getContext();
        if (!$context) {
            return false;
        }

        $contextId = $context->getId();
        $reviewId = $reviewAssignment->getId();

        // Prefer the saved static file URL (no login required); fall back to gateway
        $certUrl = $this->getSetting($contextId, 'cert_saved_url_' . $reviewId);
        if (!$certUrl) {
            $certUrl = $request->getDispatcher()->url(
                $request,
                PKPApplication::ROUTE_PAGE,
                null,
                'gateway',
                'plugin',
                ['ReviewerCertificateGatewayPlugin', 'generate'],
                ['reviewId' => $reviewId]
            );
        }

        $label = __('plugins.generic.reviewerCertificate.certificate.downloadLink');

        // Central "all certificates" page for this reviewer
        $listUrl = $request->getDispatcher()->url(
            $request,
            PKPApplication::ROUTE_PAGE,
            null,
            'gateway',
            'plugin',
            ['ReviewerCertificateGatewayPlugin', 'list']
        );
        $listLabel = __('plugins.generic.reviewerCertificate.certificate.viewAllLink');

        $output .= '<div style="margin:1.2rem 0 0;padding:.85rem 1rem;'
            . 'background:#f0f6fb;border:1px solid #c5d9ec;border-radius:5px;display:inline-block;">'
            . '<a href="' . htmlspecialchars($certUrl) . '" target="_blank" '
            . 'style="display:inline-flex;align-items:center;gap:.45rem;padding:7px 18px;'
            . 'background:#2d6a9f;color:#fff;text-decoration:none;border-radius:4px;'
            . 'font-size:13px;font-family:Arial,sans-serif;font-weight:bold;">'
            . '&#127941; ' . htmlspecialchars($label)
            . '</a>'
            . '<a href="' . htmlspecialchars($listUrl) . '" target="_blank" '
            . 'style="display:inline-block;margin-' . ($this->_isRtlLocale() ? 'right' : 'left') . ':.6rem;'
            . 'font-size:13px;font-family:Arial,sans-serif;color:#2d6a9f;text-decoration:underline;">'
            . htmlspecialchars($listLabel)
            . '</a>'
            . '</div>';

        return false;
    }

    /**
     * Hook callback (TemplateManager::display): add a "My Certificates" entry
     * to the reviewer's backend side-navigation, under "Review Assignments".
     *
     * @param array  $args  [$templateMgr, &$template, &$output]
     */
    public function addCertificatesMenuItem(string $hookName, array $args): bool
    {
        /** @var \APP\template\TemplateManager $templateMgr */
        $templateMgr = $args[0];

        // Only backend pages that render the side navigation have a 'menu' state
        $menu = $templateMgr->getState('menu');
        if (!is_array($menu) || empty($menu)) {
            return false;
        }

        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user) {
            return false;
        }

        // Show the link to reviewers (their own certificates) and to managers/
        // editors/site admins (the all-certificates admin view).
        if (!$this->_userCanSeeCertificates((int) $user->getId(), (int) $context->getId())) {
            return false;
        }

        // Point at the in-app backend page (routed via setupListHandler) so the
        // dashboard opens it in-page rather than as a standalone new window.
        $listUrl = $request->getDispatcher()->url(
            $request,
            PKPApplication::ROUTE_PAGE,
            null,
            'reviewerCertificates'
        );

        $item = [
            'name' => __('plugins.generic.reviewerCertificate.list.title'),
            'url' => $listUrl,
            'icon' => 'ReviewAssignments',
            'isCurrent' => $request->getRequestedPage() === 'reviewerCertificates',
        ];

        // Prefer nesting under the existing "Review Assignments" group;
        // otherwise add a standalone top-level item.
        if (isset($menu['reviewAssignments']['submenu']) && is_array($menu['reviewAssignments']['submenu'])) {
            $menu['reviewAssignments']['submenu']['reviewerCertificates'] = $item;
        } else {
            $menu['reviewerCertificates'] = $item;
        }

        $templateMgr->setState(['menu' => $menu]);

        return false;
    }

    /**
     * Hook callback (LoadHandler): route the "reviewerCertificates" page to the
     * backend dashboard handler so the reviewer's certificate list renders inside
     * the standard OJS backend layout (with the side navigation) instead of as a
     * standalone new window.
     *
     * @param array  $args  [&$page, &$op, &$sourceFile, &$handler]
     */
    public function setupListHandler(string $hookName, array $args): bool
    {
        $page = $args[0];
        $handler = &$args[3];

        // ── Public certificate verification (no login required) ───────────────
        if ($page === 'reviewerCertificateVerify') {
            require_once __DIR__ . '/controllers/ReviewerCertificateVerifyHandler.php';
            $verifyHandler = new \APP\plugins\generic\reviewerCertificate\controllers\ReviewerCertificateVerifyHandler();
            $verifyHandler->setPlugin($this);
            $handler = $verifyHandler;
            return true;
        }

        // ── Authenticated reviewer certificate list ───────────────────────────
        if ($page !== 'reviewerCertificates') {
            return false;
        }

        $context = Application::get()->getRequest()->getContext();
        if (!$context) {
            return false;
        }

        if (!class_exists(ReviewerCertificateListHandler::class, false)) {
            require_once __DIR__ . '/ReviewerCertificateListHandler.php';
        }

        $handler = new ReviewerCertificateListHandler($this);
        return true;
    }

    /**
     * Whether the user holds the reviewer role in the given context.
     */
    private function _userIsReviewer(int $userId, int $contextId): bool
    {
        $userGroups = UserGroup::withUserIds([$userId])
            ->withContextIds([$contextId])
            ->get();

        foreach ($userGroups as $userGroup) {
            if ((int) $userGroup->roleId === Role::ROLE_ID_REVIEWER) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user may see the certificate list page: reviewers (own
     * certificates) or managers/sub-editors/site admins (all certificates).
     */
    private function _userCanSeeCertificates(int $userId, int $contextId): bool
    {
        $userGroups = UserGroup::withUserIds([$userId])
            ->withContextIds([$contextId])
            ->get();

        foreach ($userGroups as $userGroup) {
            if (in_array((int) $userGroup->roleId, [
                Role::ROLE_ID_REVIEWER,
                Role::ROLE_ID_MANAGER,
                Role::ROLE_ID_SUB_EDITOR,
                Role::ROLE_ID_SITE_ADMIN,
            ], true)) {
                return true;
            }
        }

        return false;
    }

    // ── Deletion propagation (audit F-4) ────────────────────────────────────

    /**
     * Hook callback (Submission::delete): remove every certificate derived from
     * the deleted submission — DB row, static public file, saved-URL setting.
     */
    public function deleteCertsForSubmission(string $hookName, array $args): bool
    {
        [$submission] = $args;
        if (!$submission) {
            return false;
        }
        /** @var \APP\plugins\generic\reviewerCertificate\classes\ReviewerCertificateDAO $certDao */
        $certDao = \PKP\db\DAORegistry::getDAO('ReviewerCertificateDAO');
        $certs = $certDao->getBySubmissionId((int) $submission->getId());
        while ($cert = $certs->next()) {
            $this->_deleteCertificateArtifacts($cert);
        }
        return false;
    }

    /**
     * Hook callback (ReviewAssignment::delete): remove the certificate of the
     * deleted review assignment.
     */
    public function deleteCertsForReviewAssignment(string $hookName, array $args): bool
    {
        [$reviewAssignment] = $args;
        if (!$reviewAssignment) {
            return false;
        }
        /** @var \APP\plugins\generic\reviewerCertificate\classes\ReviewerCertificateDAO $certDao */
        $certDao = \PKP\db\DAORegistry::getDAO('ReviewerCertificateDAO');
        $cert = $certDao->getByReviewId((int) $reviewAssignment->getId());
        if ($cert) {
            $this->_deleteCertificateArtifacts($cert);
        }
        return false;
    }

    /**
     * Hook callback (User::delete): remove every certificate issued to the
     * deleted reviewer account. The user row may already be gone, so the
     * username is taken from the passed object for file cleanup.
     */
    public function deleteCertsForUser(string $hookName, array $args): bool
    {
        [$user] = $args;
        if (!$user) {
            return false;
        }
        /** @var \APP\plugins\generic\reviewerCertificate\classes\ReviewerCertificateDAO $certDao */
        $certDao = \PKP\db\DAORegistry::getDAO('ReviewerCertificateDAO');
        $certs = $certDao->getByReviewerId((int) $user->getId());
        while ($cert = $certs->next()) {
            $this->_deleteCertificateArtifacts($cert, (string) $user->getUsername());
        }
        return false;
    }

    /**
     * Hook callback (UserAction::mergeUsers): revoke (rather than transfer) the
     * removed user's certificates. Fires before the old user row is deleted.
     */
    public function revokeCertsForMergedUser(string $hookName, array $args): bool
    {
        $oldUserId = (int) ($args[0] ?? 0);
        if (!$oldUserId) {
            return false;
        }
        $oldUser = Repo::user()->get($oldUserId);
        $username = $oldUser ? (string) $oldUser->getUsername() : null;
        /** @var \APP\plugins\generic\reviewerCertificate\classes\ReviewerCertificateDAO $certDao */
        $certDao = \PKP\db\DAORegistry::getDAO('ReviewerCertificateDAO');
        $certs = $certDao->getByReviewerId($oldUserId);
        while ($cert = $certs->next()) {
            $this->_deleteCertificateArtifacts($cert, $username);
        }
        return false;
    }

    /**
     * Delete one certificate's derived artifacts: the static public HTML file
     * (both the tokenized and the legacy sequential-id filename), the
     * cert_saved_url_ plugin setting, and the DB row.
     *
     * @param \APP\plugins\generic\reviewerCertificate\classes\ReviewerCertificate $cert
     * @param ?string $usernameOverride username for the file path when the user
     *   row is already gone (User::delete)
     */
    private function _deleteCertificateArtifacts($cert, ?string $usernameOverride = null): void
    {
        $reviewId = (int) $cert->getReviewId();

        $username = $usernameOverride;
        if ($username === null || $username === '') {
            $reviewer = Repo::user()->get((int) $cert->getReviewerId());
            $username = $reviewer ? (string) $reviewer->getUsername() : null;
        }

        if ($username !== null && $username !== '') {
            $safeUsername = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $username);
            $userDir = 'public/site/images/' . $safeUsername;
            $candidates = [
                $userDir . '/reviewer_cert_' . $cert->getCertificateCode() . '.html',
                $userDir . '/reviewer_cert_' . $reviewId . '.html', // legacy pre-tokenization name
            ];
            foreach ($candidates as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
            if (is_dir($userDir)) {
                @rmdir($userDir); // succeeds only when the directory is now empty
            }
        }

        \PKP\db\DAORegistry::getDAO('PluginSettingsDAO')
            ->deleteSetting((int) $cert->getContextId(), $this->getName(), 'cert_saved_url_' . $reviewId);

        /** @var \APP\plugins\generic\reviewerCertificate\classes\ReviewerCertificateDAO $certDao */
        $certDao = \PKP\db\DAORegistry::getDAO('ReviewerCertificateDAO');
        $certDao->deleteById((int) $cert->getCertificateId());
    }

    public function getDisplayName(): string
    {
        return __('plugins.generic.reviewerCertificate.displayName');
    }

    public function getDescription(): string
    {
        return __('plugins.generic.reviewerCertificate.description');
    }

    /**
     * Add a Settings action button in the plugin list.
     * Points at the `templates` verb so the gallery row opens the template list.
     */
    public function getActions($request, $verb): array
    {
        $router = $request->getRouter();
        return array_merge(
            $this->getEnabled() ? [
                new LinkAction(
                    'settings',
                    new AjaxModal(
                        $router->url(
                            $request,
                            null,
                            null,
                            'manage',
                            null,
                            ['verb' => 'templates', 'plugin' => $this->getName(), 'category' => 'generic']
                        ),
                        $this->getDisplayName()
                    ),
                    __('manager.plugins.settings'),
                    null
                ),
            ] : [],
            parent::getActions($request, $verb)
        );
    }

    /**
     * Handle settings modal requests.
     *
     * Verbs:
     *   templates        — list all templates for this context
     *   editTemplate     — show the settings form for a specific template
     *   saveTemplate     — save the settings form for a specific template
     *   deleteTemplate   — delete a template (with guard)
     *   setDefaultTemplate — mark a template as the default
     *   settings         — legacy; redirects to the default template's edit form
     */
    public function manage($args, $request): JSONMessage
    {
        $context = $request->getContext();
        $contextId = (int) $context->getId();

        /** @var \APP\plugins\generic\reviewerCertificate\classes\ReviewerCertificateTemplateDAO $templateDao */
        $templateDao = \PKP\db\DAORegistry::getDAO('ReviewerCertificateTemplateDAO');

        switch ($request->getUserVar('verb')) {

            // ── Template list ────────────────────────────────────────────────
            case 'templates':
                $templates = $templateDao->getAllByContextId($contextId);
                $router = $request->getRouter();
                $newTemplateAction = new LinkAction(
                    'newTemplate',
                    new AjaxModal(
                        $router->url(
                            $request,
                            null,
                            null,
                            'manage',
                            null,
                            ['plugin' => $this->getName(), 'category' => 'generic', 'verb' => 'editTemplate']
                        ),
                        __('plugins.generic.reviewerCertificate.templates.newTemplate')
                    ),
                    __('plugins.generic.reviewerCertificate.templates.newTemplate')
                );
                $editTemplateActions = [];
                $setDefaultTemplateActions = [];
                $deleteTemplateActions = [];
                foreach ($templates as $template) {
                    $templateId = (int) $template->getTemplateId();
                    $editTemplateActions[$templateId] = new LinkAction(
                        'editTemplate' . $templateId,
                        new AjaxModal(
                            $router->url(
                                $request,
                                null,
                                null,
                                'manage',
                                null,
                                ['plugin' => $this->getName(), 'category' => 'generic', 'verb' => 'editTemplate', 'templateId' => $templateId]
                            ),
                            __('plugins.generic.reviewerCertificate.templates.edit')
                        ),
                        __('plugins.generic.reviewerCertificate.templates.edit')
                    );
                    if (!(int) $template->getIsDefault()) {
                        $setDefaultTemplateActions[$templateId] = new LinkAction(
                            'setDefaultTemplate' . $templateId,
                            new RemoteActionConfirmationModal(
                                $request->getSession(),
                                __('plugins.generic.reviewerCertificate.templates.verify.setDefault'),
                                __('plugins.generic.reviewerCertificate.templates.setDefault'),
                                $router->url(
                                    $request,
                                    null,
                                    null,
                                    'manage',
                                    null,
                                    ['plugin' => $this->getName(), 'category' => 'generic', 'verb' => 'setDefaultTemplate', 'templateId' => $templateId]
                                ),
                                'primary'
                            ),
                            __('plugins.generic.reviewerCertificate.templates.setDefault')
                        );
                        $deleteTemplateActions[$templateId] = new LinkAction(
                            'deleteTemplate' . $templateId,
                            new RemoteActionConfirmationModal(
                                $request->getSession(),
                                __('plugins.generic.reviewerCertificate.templates.verify.delete'),
                                __('plugins.generic.reviewerCertificate.templates.delete'),
                                $router->url(
                                    $request,
                                    null,
                                    null,
                                    'manage',
                                    null,
                                    ['plugin' => $this->getName(), 'category' => 'generic', 'verb' => 'deleteTemplate', 'templateId' => $templateId]
                                ),
                                'negative'
                            ),
                            __('plugins.generic.reviewerCertificate.templates.delete')
                        );
                    }
                }
                $templateMgr = \APP\template\TemplateManager::getManager($request);
                $templateMgr->assign([
                    'plugin' => $this,
                    'pluginName' => $this->getName(),
                    'templates' => $templates,
                    'newTemplateAction' => $newTemplateAction,
                    'editTemplateActions' => $editTemplateActions,
                    'setDefaultTemplateActions' => $setDefaultTemplateActions,
                    'deleteTemplateActions' => $deleteTemplateActions,
                ]);
                return new JSONMessage(true, $templateMgr->fetch($this->getTemplateResource('templatesBackend.tpl')));

                // ── Edit / new template ──────────────────────────────────────────
            case 'editTemplate':
                $templateId = (int) ($request->getUserVar('templateId') ?: 0);
                if ($templateId) {
                    // Ownership guard (audit F-2): mirrors deleteTemplate/setDefaultTemplate —
                    // the template row must exist and belong to the caller's context.
                    $existing = $templateDao->getById($templateId);
                    if (!$existing || (int) $existing->getContextId() !== $contextId) {
                        return new JSONMessage(false, __('plugins.generic.reviewerCertificate.templates.error.notFound'));
                    }
                }
                if (!class_exists(ReviewerCertificateSettingsForm::class, false)) {
                    require_once __DIR__ . '/ReviewerCertificateSettingsForm.php';
                }
                // Audit F-6: no row insert on this GET-reachable verb (no CSRF token rides a
                // GET). A "new template" renders a virtual form (templateId 0); the row is
                // created by the settings form's execute() on the CSRF-validated save POST.
                $form = new ReviewerCertificateSettingsForm($this, $contextId, $templateId);
                $form->initData();
                $form->setData('templateId', $templateId);
                $form->setData('isNewTemplate', $templateId ? 0 : 1);
                return new JSONMessage(true, $form->fetch($request));

                // ── Save template ────────────────────────────────────────────────
            case 'saveTemplate':
                // templateId semantics (audit F-2/F-6): >0 = update that (ownership-guarded)
                // template; 0 with isNewTemplate = create a fresh row inside the CSRF-validated
                // execute(); 0 without isNewTemplate = legacy "default template" save.
                $templateId = (int) ($request->getUserVar('templateId') ?: 0);
                $isNewTemplate = !$templateId && $request->getUserVar('isNewTemplate');
                if ($templateId) {
                    // Ownership guard (audit F-2): mirrors deleteTemplate/setDefaultTemplate.
                    $existing = $templateDao->getById($templateId);
                    if (!$existing || (int) $existing->getContextId() !== $contextId) {
                        return new JSONMessage(false, __('plugins.generic.reviewerCertificate.templates.error.notFound'));
                    }
                }
                if (!class_exists(ReviewerCertificateSettingsForm::class, false)) {
                    require_once __DIR__ . '/ReviewerCertificateSettingsForm.php';
                }
                $form = new ReviewerCertificateSettingsForm(
                    $this,
                    $contextId,
                    $templateId ? $templateId : ($isNewTemplate ? 0 : null)
                );
                $form->readInputData();
                if ($form->validate()) {
                    $form->execute();
                    return new JSONMessage(true);
                }
                $form->setData('templateId', $templateId);
                $form->setData('isNewTemplate', $templateId ? 0 : 1);
                return new JSONMessage(true, $form->fetch($request));

                // ── Delete template ──────────────────────────────────────────────
            case 'deleteTemplate':
                if (!$request->checkCSRF()) {
                    return new JSONMessage(false, __('form.csrfInvalid'));
                }
                $templateId = (int) ($request->getUserVar('templateId') ?: 0);
                if (!$templateId) {
                    return new JSONMessage(false, __('plugins.generic.reviewerCertificate.templates.error.noTemplate'));
                }

                $templates = $templateDao->getAllByContextId($contextId);

                // Guard: refuse to delete if it is the only template.
                if (count($templates) <= 1) {
                    return new JSONMessage(false, __('plugins.generic.reviewerCertificate.templates.error.cannotDeleteLast'));
                }

                // Guard: find the template being deleted, verify it belongs to this context.
                $toDelete = $templateDao->getById($templateId);
                if (!$toDelete || (int) $toDelete->getContextId() !== $contextId) {
                    return new JSONMessage(false, __('plugins.generic.reviewerCertificate.templates.error.notFound'));
                }

                // If deleting the current default, promote another template.
                if ((int) $toDelete->getIsDefault() === 1) {
                    foreach ($templates as $candidate) {
                        if ((int) $candidate->getTemplateId() !== $templateId) {
                            $templateDao->setDefault((int) $candidate->getTemplateId(), $contextId);
                            break;
                        }
                    }
                }

                $templateDao->deleteById($templateId);
                return new JSONMessage(true);

                // ── Set default template ─────────────────────────────────────────
            case 'setDefaultTemplate':
                if (!$request->checkCSRF()) {
                    return new JSONMessage(false, __('form.csrfInvalid'));
                }
                $templateId = (int) ($request->getUserVar('templateId') ?: 0);
                if (!$templateId) {
                    return new JSONMessage(false, __('plugins.generic.reviewerCertificate.templates.error.noTemplate'));
                }
                $template = $templateDao->getById($templateId);
                if (!$template || (int) $template->getContextId() !== $contextId) {
                    return new JSONMessage(false, __('plugins.generic.reviewerCertificate.templates.error.notFound'));
                }
                $templateDao->setDefault($templateId, $contextId);
                return new JSONMessage(true);

                // ── Legacy "settings" verb — redirect to default template edit ────
            case 'settings':
                $defaultTemplate = $templateDao->getDefault($contextId);
                $defaultTemplateId = $defaultTemplate ? (int) $defaultTemplate->getTemplateId() : null;
                if (!class_exists(ReviewerCertificateSettingsForm::class, false)) {
                    require_once __DIR__ . '/ReviewerCertificateSettingsForm.php';
                }
                $form = new ReviewerCertificateSettingsForm($this, $contextId, $defaultTemplateId);

                if ($request->getUserVar('save')) {
                    $form->readInputData();
                    if ($form->validate()) {
                        $form->execute();
                        return new JSONMessage(true);
                    }
                } else {
                    $form->initData();
                }
                return new JSONMessage(true, $form->fetch($request));
        }

        return parent::manage($args, $request);
    }

    /**
     * Provide the install migration that creates the plugin's tables.
     * OJS runs this automatically when the plugin is installed.
     */
    public function getInstallMigration()
    {
        require_once __DIR__ . '/classes/migration/ReviewerCertificateInstallMigration.php';
        return new \APP\plugins\generic\reviewerCertificate\classes\migration\ReviewerCertificateInstallMigration();
    }
}
