<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Phase 14.5 (owner 09-12 20:01: "galat ho raha ho to khud suggest kare, ungli pakad ke le jaye, click kare to wahin chali jaye").
 * While a form is filled, the back end looks at what is typed and says, on that box, what looks wrong – with the fix as one click.
 * Nothing is changed by itself; every hint is a suggestion. Rules live here, in one place, for every form that has these boxes.
 * A hint: [field, text, level (warn / info), fix: [field => value] | null, fix_label].
 */
class FormHints
{
    public static function check(string $formKey, array $v, ?int $id = null): array
    {
        $out = []; $has = fn ($k) => isset($v[$k]) && $v[$k] !== '' && $v[$k] !== null; $num = fn ($k) => $has($k) && is_numeric(str_replace(',', '.', (string) $v[$k])) ? (float) str_replace(',', '.', (string) $v[$k]) : null;
        $add = function (string $f, string $text, ?array $fix = null, string $label = 'Use this', string $level = 'warn') use (&$out) { $out[] = ['field' => $f, 'text' => $text, 'fix' => $fix, 'fix_label' => $label, 'level' => $level]; };

        // weight and its unit
        if (($w = $num('weight')) !== null) {
            $u = strtoupper((string) ($v['weight_unit'] ?? ''));
            if (array_key_exists('weight_unit', $v) && $u === '') $add('weight_unit', 'The weight has no unit.', ['weight_unit' => 'KG'], 'Kilograms (kg)');
            elseif ($u === 'KG' && $w >= 50) $add('weight', "$w kg is very heavy for one item – did you mean $w g?", ['weight_unit' => 'G'], "Make it $w g");
            elseif ($u === 'G' && $w > 0 && $w < 1) $add('weight', "$w g is very light – did you mean $w kg?", ['weight_unit' => 'KG'], "Make it $w kg");
            elseif ($u === 'LB' && $w >= 100) $add('weight', "$w lb is very heavy – did you mean $w oz?", ['weight_unit' => 'OZ'], "Make it $w oz");
        }
        // size and its unit
        $dims = array_filter(['dim_l' => $num('dim_l'), 'dim_w' => $num('dim_w'), 'dim_h' => $num('dim_h')], fn ($x) => $x !== null);
        if ($dims) {
            $u = strtoupper((string) ($v['dim_unit'] ?? ''));
            if (array_key_exists('dim_unit', $v) && $u === '') $add('dim_unit', 'The size has no unit.', ['dim_unit' => 'CM'], 'Centimetres (cm)');
            elseif ($u === 'MM' && max($dims) < 5) $add('dim_l', 'Under 5 mm on every side is very small – did you mean centimetres?', ['dim_unit' => 'CM'], 'Make it cm');
            elseif ($u === 'CM' && max($dims) > 300) $add('dim_l', 'Over 3 metres on a side – did you mean millimetres?', ['dim_unit' => 'MM'], 'Make it mm');
            elseif ($u === 'M' && max($dims) > 10) $add('dim_l', 'Over 10 metres – did you mean centimetres?', ['dim_unit' => 'CM'], 'Make it cm');
            if (count($dims) < 3 && count($dims) > 0) $add(array_key_first(array_diff_key(['dim_l' => 1, 'dim_w' => 1, 'dim_h' => 1], $dims)), 'Length, width and height go together – one of them is empty.', null, '', 'info');
        }
        // SKU: capitals, no spaces; already used
        foreach (['sku_vendor', 'sku'] as $sf) if ($has($sf)) {
            $s = (string) $v[$sf]; $clean = strtoupper(preg_replace('/\s+/', '-', trim($s)));
            if ($clean !== $s) $add($sf, 'A SKU is kept in capitals without spaces.', [$sf => $clean], "Make it $clean", 'info');
            if (in_array($formKey, ['product', 't_product_vendor'], true) && ($o = DB::table('t_product_vendors')->where('fk_id_ent', Context::ent())->where('SKU_VENDOR', $clean)->when($id, fn ($q) => $q->where('id', '<>', $id))->first(['id', 'product_name_vendor'])))
                $add($sf, "$clean is already used by \"" . $o->product_name_vendor . '"', [$sf => self::nextSku($clean)], 'Use ' . self::nextSku($clean));
        }
        // a product name typed all in capitals
        foreach (['product_name_vendor', 'product_name'] as $nf) if ($has($nf)) { $n = (string) $v[$nf]; if (mb_strlen($n) > 8 && $n === mb_strtoupper($n) && preg_match('/[A-Z]{4}/', $n)) $add($nf, 'Written all in capitals – marketplaces show names in normal case.', [$nf => mb_convert_case(mb_strtolower($n), MB_CASE_TITLE)], 'Normal case', 'info'); }
        // selling under cost
        $cost = $num('cost') ?? $num('landing_price') ?? $num('expected_unit_cost'); $price = $num('price') ?? $num('sale_price');
        if ($cost !== null && $price !== null && $price > 0 && $price < $cost) $add(isset($v['price']) ? 'price' : 'sale_price', "The sale price is under the cost ($cost) – every sale loses money.", null, '', 'warn');
        if ($cost !== null && $cost > 0 && ($price === null || $price == 0) && (array_key_exists('price', $v) || array_key_exists('sale_price', $v))) { $sug = round($cost * (float) Settings::get('PRICE_SUGGEST_MARKUP', Context::ent(), 2.5), 2) - 0.01; $add(isset($v['price']) ? 'price' : 'sale_price', 'No sale price yet – a usual starting price is cost × 2.5.', [isset($v['price']) ? 'price' : 'sale_price' => number_format(max(0.99, $sug), 2, '.', '')], 'Use ' . number_format(max(0.99, $sug), 2)); }
        // EAN / barcode check digit
        foreach (['ean', 'upc', 'barcode'] as $bf) if ($has($bf)) { $b = preg_replace('/\D/', '', (string) $v[$bf]); if (in_array(strlen($b), [8, 12, 13, 14], true) && ! self::gtinOk($b)) $add($bf, 'The last digit of this barcode does not check out – a typing mistake?', null, '', 'warn'); elseif (! in_array(strlen($b), [8, 12, 13, 14], true)) $add($bf, 'A barcode has 8, 12, 13 or 14 digits.', null, '', 'warn'); }
        return array_merge($out, self::byType($formKey, $v, array_column($out, 'field')));
    }

    public const MAIL_TYPOS = ['gmial.com' => 'gmail.com', 'gmai.com' => 'gmail.com', 'gmail.co' => 'gmail.com', 'gamil.com' => 'gmail.com', 'gmail.con' => 'gmail.com', 'hotmial.com' => 'hotmail.com', 'hotmail.co' => 'hotmail.com', 'yaho.com' => 'yahoo.com', 'yahoo.con' => 'yahoo.com', 'outlok.com' => 'outlook.com', 'outlook.co' => 'outlook.com', 'icloud.co' => 'icloud.com'];

    /**
     * Owner 09-12 23:18 / 23:46 – smart hints on EVERY form, by the kind of box (from the central field list, never per page):
     * e-mail, phone, link, date, percent, money / number, post code, names. One hint per box; the box's own rules above come first.
     */
    public static function byType(string $formKey, array $v, array $done = []): array
    {
        $out = []; $add = function (string $f, string $text, ?array $fix = null, string $label = 'Use this', string $level = 'info') use (&$out, &$done) { if (in_array($f, $done, true)) return; $done[] = $f; $out[] = ['field' => $f, 'text' => $text, 'fix' => $fix, 'fix_label' => $label, 'level' => $level]; };
        try { $fields = RecordService::allStored($formKey); } catch (\Throwable $e) { return []; }
        $today = date('Y-m-d');
        foreach ($fields as $fd) {
            $k = (string) ($fd['field_name'] ?? $fd['column_name'] ?? ''); if ($k === '' || ! array_key_exists($k, $v) || is_array($v[$k])) continue;
            $raw = (string) $v[$k]; $x = trim($raw); if ($x === '' || ! empty($fd['secret'])) continue;
            $type = (string) ($fd['type'] ?? ''); $name = strtolower($k . ' ' . ($fd['label'] ?? ''));
            if ($type === 'email' || str_contains($name, 'email') || str_contains($name, 'e-mail')) {
                $m = mb_strtolower(preg_replace('/\s+/', '', $x)); [$user, $dom] = array_pad(explode('@', $m, 2), 2, '');
                if (isset(self::MAIL_TYPOS[$dom])) { $add($k, "\"$dom\" looks like a typing slip.", [$k => $user . '@' . self::MAIL_TYPOS[$dom]], 'Use ' . $user . '@' . self::MAIL_TYPOS[$dom], 'warn'); continue; }
                if (! filter_var($m, FILTER_VALIDATE_EMAIL)) { $add($k, 'This is not a complete e-mail address (name@place.com).', null, '', 'warn'); continue; }
                if ($m !== $raw) $add($k, 'E-mail addresses are kept in small letters without spaces.', [$k => $m], 'Make it ' . $m);
                continue;
            }
            if ($type === 'phone' || preg_match('/\b(phone|mobile|whatsapp|tel)\b/', $name)) {
                $d = preg_replace('/[^\d+]/', '', $x);
                if (preg_match('/^07\d{9}$/', $d)) { $add($k, 'A UK mobile – kept with its country code so WhatsApp and calls work from anywhere.', [$k => '+44' . substr($d, 1)], 'Make it +44' . substr($d, 1)); continue; }
                if (preg_match('/^03\d{9}$/', $d)) { $add($k, 'A Pakistan mobile – kept with its country code.', [$k => '+92' . substr($d, 1)], 'Make it +92' . substr($d, 1)); continue; }
                if (preg_match('/^00(\d{8,15})$/', $d, $mm)) { $add($k, 'International numbers are kept with + instead of 00.', [$k => '+' . $mm[1]], 'Make it +' . $mm[1]); continue; }
                if (strlen(ltrim($d, '+')) < 7) { $add($k, 'Too few digits for a phone number.', null, '', 'warn'); continue; }
                if ($d !== $x && str_starts_with($d, '+')) $add($k, 'Numbers are kept without spaces or dashes.', [$k => $d], 'Make it ' . $d);
                continue;
            }
            if ($type === 'link' || $type === 'url') {
                if (! preg_match('#^https?://#i', $x) && preg_match('/^[\w.-]+\.[a-z]{2,}(\/.*)?$/i', $x)) $add($k, 'A web address starts with https://', [$k => 'https://' . $x], 'Make it https://' . $x);
                elseif (str_starts_with(strtolower($x), 'http://')) $add($k, 'Most sites now use https://', [$k => 'https://' . substr($x, 7)], 'Use https://');
                continue;
            }
            if (in_array($type, ['date', 'datetime'], true) && preg_match('/^(\d{4})-\d{2}-\d{2}/', $x, $mm)) {
                $y = (int) $mm[1]; $cy = (int) date('Y');
                if ($y < 2000 || $y > $cy + 10) { $add($k, "The year $y looks wrong – please check it.", null, '', 'warn'); continue; }
                if (preg_match('/(birth|dob)/', $name) && $y > $cy - 14) { $add($k, 'This date of birth makes the person a child – please check the year.', null, '', 'warn'); continue; }
                if (preg_match('/(order|paid|payment|invoice|booked|received|d_expense|po date|sold)/', $name) && substr($x, 0, 10) > date('Y-m-d', strtotime('+1 day'))) $add($k, 'This date is in the future – is that right?', [$k => $today], 'Make it today');
                if (preg_match('/(expiry|expires|valid until|due|deadline|delivery)/', $name) && substr($x, 0, 10) < $today) $add($k, 'This date has already passed.', null, '', 'info');
                continue;
            }
            if (in_array($type, ['number', 'money', 'percent', 'decimal', 'integer'], true) || preg_match('/(pct|percent|%|share|rate)/', $name)) {
                $n = is_numeric(str_replace(',', '', $x)) ? (float) str_replace(',', '', $x) : null;
                if ($n === null) { if (preg_match('/^\s*[£$€]?\s*[\d,.]+\s*$/u', $x)) $add($k, 'Only the number goes in this box.', [$k => preg_replace('/[^\d.]/', '', $x)], 'Keep the number'); continue; }
                if (($type === 'percent' || preg_match('/(pct|percent|%)/', $name)) && ($n > 100 || $n < 0)) { $add($k, 'A percentage is between 0 and 100.', null, '', 'warn'); continue; }
                if ($n < 0 && ! preg_match('/(adjust|balance|profit|diff|change|correction)/', $name)) { $add($k, 'A minus amount here is unusual – is that right?', [$k => (string) abs($n)], 'Make it ' . abs($n), 'warn'); continue; }
                continue;
            }
            if (preg_match('/(post_?code|postcode|zip)/', $name)) {
                $pc = strtoupper(preg_replace('/\s+/', '', $x));
                if (preg_match('/^([A-Z]{1,2}\d[A-Z\d]?)(\d[A-Z]{2})$/', $pc, $mm) && ($nice = $mm[1] . ' ' . $mm[2]) !== $x) $add($k, 'UK post codes are written in capitals with one space.', [$k => $nice], 'Make it ' . $nice);
                continue;
            }
            if ($type === 'text' && preg_match('/(name|title|company)/', $name) && ! preg_match('/(user|login|sku|code)/', $name)) {
                $clean = preg_replace('/\s{2,}/', ' ', $x);
                if ($clean !== $raw) $add($k, 'Extra spaces in the name.', [$k => $clean], 'Remove them');
            }
        }
        return $out;
    }

    public static function nextSku(string $sku): string
    {
        $n = 2; while (DB::table('t_product_vendors')->where('fk_id_ent', Context::ent())->where('SKU_VENDOR', "$sku-$n")->exists() && $n < 999) $n++; return "$sku-$n";
    }

    public static function gtinOk(string $d): bool
    {
        $sum = 0; $digits = array_map('intval', str_split($d)); $check = array_pop($digits);
        foreach (array_reverse($digits) as $i => $x) $sum += $x * ($i % 2 === 0 ? 3 : 1);
        return (10 - $sum % 10) % 10 === $check;
    }
}
