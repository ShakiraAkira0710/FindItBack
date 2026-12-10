<?php
/**
 * Terms of Use and Privacy Notice version management and acceptance helpers.
 * Keeps Terms acceptance and Privacy acknowledgment tracked independently.
 */

if (!defined('FIB_LEGAL_LOADED')) {
    define('FIB_LEGAL_LOADED', true);

    define('FIB_DEFAULT_TERMS_VERSION', '2026.1');
    define('FIB_DEFAULT_PRIVACY_VERSION', '2026.1');
    define('FIB_TERMS_EFFECTIVE_DATE', 'December 6, 2026');
    define('FIB_PRIVACY_EFFECTIVE_DATE', 'December 6, 2026');

    /**
     * Resolve active document versions and enforcement mode cleanly.
     */
    function getCurrentLegalVersions(?PDO $pdo = null): array {
        $termsVer = FIB_DEFAULT_TERMS_VERSION;
        $privacyVer = FIB_DEFAULT_PRIVACY_VERSION;
        $policy = 'version_mismatch';

        if (function_exists('getSystemSettings')) {
            $settings = getSystemSettings($pdo);
            if (!empty($settings['terms_version'])) {
                $termsVer = mb_substr(trim((string)$settings['terms_version']), 0, 32);
            }
            if (!empty($settings['privacy_version'])) {
                $privacyVer = mb_substr(trim((string)$settings['privacy_version']), 0, 32);
            }
            if (!empty($settings['legal_reaccept_policy']) && in_array($settings['legal_reaccept_policy'], ['version_mismatch', 'require_all', 'off'], true)) {
                $policy = (string)$settings['legal_reaccept_policy'];
            }
        }

        return [
            'terms_version'   => $termsVer,
            'privacy_version' => $privacyVer,
            'policy'          => $policy,
            'terms_date'      => FIB_TERMS_EFFECTIVE_DATE,
            'privacy_date'    => FIB_PRIVACY_EFFECTIVE_DATE,
        ];
    }

    /**
     * Check whether a user row matches the latest Terms AND Privacy versions.
     */
    function hasAcceptedCurrentLegal(array $userRow, array $versions): bool {
        $uTerms = trim((string)($userRow['terms_accepted_version'] ?? ''));
        $uPrivacy = trim((string)($userRow['privacy_acknowledged_version'] ?? ''));
        return $uTerms !== '' && $uTerms === $versions['terms_version']
            && $uPrivacy !== '' && $uPrivacy === $versions['privacy_version'];
    }

    /**
     * Determine whether an authenticated account must re-acknowledge updated legal documents.
     * - 'off': never blocks navigation.
     * - 'version_mismatch' (default): prompts any user whose previously recorded version differs
     *   from current active version (material update), without trapping pre-migration accounts
     *   or repeatedly prompting users who already accepted the active version.
     * - 'require_all': prompts every user whose accepted versions do not match current versions.
     */
    function userNeedsLegalReacceptance(array $userRow, ?PDO $pdo = null): bool {
        $versions = getCurrentLegalVersions($pdo);
        $policy = $versions['policy'];
        if ($policy === 'off') {
            return false;
        }

        $uTerms = trim((string)($userRow['terms_accepted_version'] ?? ''));
        $uPrivacy = trim((string)($userRow['privacy_acknowledged_version'] ?? ''));

        if ($policy === 'require_all') {
            return !hasAcceptedCurrentLegal($userRow, $versions);
        }

        // 'version_mismatch': force re-acceptance whenever a prior version is recorded and outdated
        $termsOutdated = ($uTerms !== '' && $uTerms !== $versions['terms_version']);
        $privacyOutdated = ($uPrivacy !== '' && $uPrivacy !== $versions['privacy_version']);
        return $termsOutdated || $privacyOutdated;
    }

    /**
     * Persist separate Terms acceptance & Privacy acknowledgment versions + timestamps and log audit.
     */
    function recordUserLegalAcceptance(
        PDO $pdo,
        int $userId,
        ?string $termsVersion = null,
        ?string $privacyVersion = null,
        string $auditAction = 'legal_consent_recorded'
    ): bool {
        if ($userId <= 0) {
            return false;
        }
        $versions = getCurrentLegalVersions($pdo);
        $tVer = mb_substr(trim((string)($termsVersion ?: $versions['terms_version'])), 0, 32);
        $pVer = mb_substr(trim((string)($privacyVersion ?: $versions['privacy_version'])), 0, 32);

        $upd = $pdo->prepare(
            "UPDATE users
             SET terms_accepted_version = ?,
                 terms_accepted_at = NOW(),
                 privacy_acknowledged_version = ?,
                 privacy_acknowledged_at = NOW()
             WHERE id = ?"
        );
        $ok = $upd->execute([$tVer, $pVer, $userId]);

        if ($ok && function_exists('logAudit')) {
            logAudit(
                $pdo,
                $userId,
                $auditAction,
                'user',
                $userId,
                "Recorded Terms of Use v{$tVer} acceptance and Privacy Notice v{$pVer} acknowledgment"
            );
        }
        return $ok;
    }
}
