<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * Phase 9.4 (owner 05-12 03:59 / 04:08 "not at every step"): the sensitive zone – ONE list, ONE door.
 * Built on what was there: SecureStep (R-G_CORE-59 / 98 – the phone-app code once per session, asked again after SECURE_REASK_MINUTES without
 * activity; owner decision #107 = 60 minutes) and Settings › Choices SECURE_FORMS (pages that ask the code). What is new:
 *   - the zone is this one list: the tables below (every form / list / record of them) + the Owner's SECURE_FORMS + the screens in PATHS;
 *   - one code opens the WHOLE zone for this session; nothing outside the zone ever asks;
 *   - every answer carries X-Zone (open / closed) → a small "🔓 Sensitive zone open · Close now" chip in the top bar; Close now shuts it at once.
 */
class SensitiveZone
{
    public const TABLES = [
        't_account_banks' => 'Bank accounts', 't_account_credit_cards' => 'Cards', 't_account_paypal' => 'PayPal', 't_account_bank_questions' => 'Bank questions',
        't_account_photo_ids' => 'IDs / photo IDs', 't_account_2fa' => 'Two-step codes of accounts',
        'fin_investor_agreements' => 'Partner agreements', 'fin_investor_ledger' => 'Partner ledger', 'fin_withdrawals' => 'Partner withdrawals', 'fin_partner_users' => 'Partner logins',
        'tax_periods' => 'Tax returns', 'tax_entries' => 'Tax entries',
    ];
    /** screens of the zone (not forms): backups, security settings */
    public const PATHS = '#^api/(backups(/|$)|me/two-step-off$|me/recovery-codes$|users/\d+/two-step-off$|access-cards/\d+$)#';
    public const SCREENS = ['Backups', 'Security settings (who may open secrets, view only, two-step off)', 'Reveal of any secret value'];

    public static function inZone(string $formKey, ?int $ent = null): bool
    {
        $t = Registry::table($formKey);
        return ($t && isset(self::TABLES[$t])) || in_array($formKey, Choices::list('SECURE_FORMS', $ent), true);
    }

    public static function pathInZone(Request $r): bool
    {
        $p = ltrim($r->path(), '/'); $u = $r->user();
        if (preg_match('#^api/access-cards/\d+$#', $p)) return ! $r->isMethod('GET') && Perm::has($u, 'admin.permissions');      // looking at the cards is not the zone; changing them is (who may not, is refused without a code)
        if (str_starts_with($p, 'api/backups')) return SecretLock::realOwner($u);
        if (preg_match('#^api/users/\d+/two-step-off$#', $p)) return SecretLock::realOwner($u);
        if (preg_match('#^api/me/passkeys(/|$)#', $p)) return ! $r->isMethod('GET');      // Phase 9.7 adding / removing a fingerprint key is a security change      // not the Owner → plainly refused, never asked a code first
        return (bool) preg_match(self::PATHS, $p);
    }

    /** Open for this session? (the code given and not idle past the time) */
    public static function open(Request $r): bool
    {
        if (! $r->hasSession() || ! ($u = $r->user())) return false;
        $ok = (int) $r->session()->get('secure_ok_at', 0); if (! $ok) return false;
        $prev = $r->attributes->get('secure_prev_seen') ?? $r->session()->get('secure_seen');
        return ! $prev || time() - (int) $prev <= SecureStep::minutes((int) (Context::ent() ?: 0) ?: null) * 60;
    }

    /**
     * The step at the door of a zone page / screen. Until two-step is made for every login (9.6), a login WITHOUT two-step is not shut out of the
     * pages that joined the zone in 9.4 (it would lock the Owner out of his own access cards); the pages that always asked (SECURE_FORMS) and every
     * Reveal keep asking to set it up. A login WITH two-step is always asked its code.
     */
    public static function needed(Request $r, object $u, bool $always = false): ?array
    {
        $need = SecureStep::needed($r, $u);
        return ($need && ($need['need'] ?? '') === 'SETUP' && ! $always && ! TwoStep::required($u)) ? null : $need;      // Phase 9.6: with two-step for everybody, the zone asks it of everybody
    }

    public static function close(Request $r): void { if ($r->hasSession()) $r->session()->forget('secure_ok_at'); }

    /** What is in the zone – one list (for the security page and the guide). */
    public static function list(?int $ent = null): array
    {
        $forms = Choices::list('SECURE_FORMS', $ent);
        return ['tables' => array_values(self::TABLES), 'forms' => $forms, 'screens' => self::SCREENS, 'minutes' => SecureStep::minutes($ent)];
    }
}
