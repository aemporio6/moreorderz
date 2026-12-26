<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 26-12 17:35 (part 2): "Bilal ko Sample North ka VA bana do", "Farah can refund for 3 days", "सना सिर्फ देखे" – one sentence fills the form, HE presses Save.
 * Plain rules, no paid service and nothing written here: the answer is what would be changed, and what was not understood is asked, never guessed.
 * English, Roman Urdu and Devanagari letters; a name is found by its sounds (consonants), so सना / Sana / Sanaa are the same.
 */
class AccessWords
{
    private const DEV = ['क्ष' => 'ksh', 'ज्ञ' => 'gy', 'क़' => 'q', 'ख़' => 'kh', 'ग़' => 'gh', 'ज़' => 'z', 'ड़' => 'r', 'ढ़' => 'rh', 'फ़' => 'f', 'क' => 'k', 'ख' => 'kh', 'ग' => 'g', 'घ' => 'gh', 'ङ' => 'n', 'च' => 'ch', 'छ' => 'chh', 'ज' => 'j', 'झ' => 'jh', 'ञ' => 'n', 'ट' => 't', 'ठ' => 'th', 'ड' => 'd', 'ढ' => 'dh', 'ण' => 'n', 'त' => 't', 'थ' => 'th', 'द' => 'd', 'ध' => 'dh', 'न' => 'n',
        'प' => 'p', 'फ' => 'f', 'ब' => 'b', 'भ' => 'bh', 'म' => 'm', 'य' => 'y', 'र' => 'r', 'ल' => 'l', 'व' => 'v', 'श' => 'sh', 'ष' => 'sh', 'स' => 's', 'ह' => 'h', 'अ' => 'a', 'आ' => 'a', 'इ' => 'i', 'ई' => 'i', 'उ' => 'u', 'ऊ' => 'u', 'ए' => 'e', 'ऐ' => 'ai', 'ओ' => 'o', 'औ' => 'au', 'ऑ' => 'o', 'ऍ' => 'e', 'ा' => 'a', 'ि' => 'i', 'ी' => 'i', 'ु' => 'u', 'ू' => 'u', 'े' => 'e', 'ै' => 'ai', 'ो' => 'o', 'ौ' => 'au', 'ॉ' => 'o', 'ॅ' => 'e',
        'ं' => 'n', 'ँ' => 'n', 'ः' => '', '्' => '', '़' => '', 'ृ' => 'ri', '।' => ' ', '०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9'];
    private const NUM = ['ek' => 1, 'one' => 1, 'do' => 2, 'two' => 2, 'teen' => 3, 'tin' => 3, 'three' => 3, 'char' => 4, 'four' => 4, 'panch' => 5, 'panj' => 5, 'five' => 5, 'chhe' => 6, 'che' => 6, 'six' => 6, 'saat' => 7, 'sat' => 7, 'seven' => 7, 'das' => 10, 'ten' => 10];
    private const JOBS = ['manager' => 'MANAGER', 'mainejr' => 'MANAGER', 'partanar' => 'PARTNER', 'fainens' => 'FINANCE', 'akauntent' => 'ACCOUNTANT', 'sorsing' => 'SOURCING', 'veyarhaus' => 'WAREHOUSE', 'veyar haus' => 'WAREHOUSE', 'tiel' => 'TL', 'maneger' => 'MANAGER', 'mainejar' => 'MANAGER', 'partner' => 'PARTNER', 'finance' => 'FINANCE', 'accountant' => 'ACCOUNTANT', 'sourcing' => 'SOURCING', 'buyer' => 'SOURCING', 'warehouse' => 'WAREHOUSE', 'godam' => 'WAREHOUSE', 'team leader' => 'TL', 'team lead' => 'TL', 'tl' => 'TL', 'va' => 'VA', 'via' => 'VA', 'vie' => 'VA', 'assistant' => 'VA'];
    private const AREAS = ['buying' => 'buying|buy|kharid\w*|kharidari|purchas\w*', 'stock' => 'stock|stok|inventory|maal', 'selling' => 'selling|sales|sell|orders?|bech\w*|farokht', 'money' => 'money|paisa|paise|paison|bank|banking|accounts', 'partners' => 'partners|investors?', 'work' => 'team|staff|log|tasks?', 'setup' => 'setup|settings?|setting'];
    private const FUN = ['refunds?|rifand|rifnd|riphand' => 'refund', 'export|ek\w*port\w*|download|daunlod|daunalod|nikal na' => '#export', 'delete|dilit|mitana|mitane|mita' => '#delete', 'cost|profit|munafa|laagat' => '#money'];

    private static function plain(string $s): string
    {
        $s = preg_replace('/([\x{0915}-\x{0939}\x{0958}-\x{095F}]\x{093C}?)(?=[\x{0915}-\x{0939}\x{0958}-\x{095F}\x{0902}\x{0901}])/u', '$1अ', $s) ?? $s; $s = strtr($s, self::DEV); /* हटा = hata, not hta: the a that is spoken but not written */ $s = strtr(mb_strtolower($s), ['ā' => 'a', 'ī' => 'i', 'ū' => 'u', '’' => "'"]); return trim(preg_replace('/\s+/u', ' ', preg_replace('/[^a-z0-9@._\'\-\/ ]+/u', ' ', $s)));
    }

    /** The sounds of a word: consonants only, look-alikes made one. */
    public static function sound(string $w): string
    {
        $w = self::plain($w); $w = preg_replace('/[^a-z0-9]/', '', $w); $w = strtr($w, ['chh' => 'C', 'ch' => 'C', 'sh' => 's', 'ph' => 'f', 'kh' => 'k', 'gh' => 'g', 'th' => 't', 'dh' => 'd', 'bh' => 'b', 'jh' => 'j', 'rh' => 'r', 'ck' => 'k', 'x' => 'ks', 'q' => 'k', 'c' => 'k', 'z' => 'j', 'w' => 'v']);
        $f = $w !== '' && strpbrk($w[0], 'aeiouy') ? 'a' : ''; return $f . preg_replace('/(.)\1+/', '$1', preg_replace('/[aeiouyh]/', '', $w));
    }

    private static function near(string $a, string $b): bool { return $a !== '' && ($a === $b || (strlen($a) > 5 && strlen($b) > 5 && levenshtein($a, $b) <= 1)); }

    /**
     * @return array ok, say (what it understood, in words), changes (id => the same parts the page keeps before Save), open (a window to open, filled in), ask (what is missing), pick (more than one thing fits)
     */
    public static function read(string $text, object $by): array
    {
        $raw = trim($text); $t = ' ' . self::plain($raw) . ' '; $out = ['ok' => false, 'say' => [], 'changes' => (object) [], 'open' => null, 'ask' => null, 'pick' => null]; $ask = fn (string $q, ?array $pick = null) => ['ask' => $q, 'pick' => $pick] + $out;
        $has = function (string $re) use (&$t): bool { return (bool) preg_match('/(?<![a-z0-9])(?:' . $re . ')(?![a-z0-9])/', $t); };

        // ---- a person written with the whole name comes first (a login can be called like a shop) ----
        $people = DB::table('t_users')->get(['id', 'display_name', 'login_id', 'role_code', 'custom_role', 'f_active'])->each(function ($u) { $u->display_name = trim((string) ($u->display_name ?: $u->login_id)); })->reject(fn ($u) => $u->role_code === 'OWNER' && ! $u->custom_role); $who = []; $rest = $t;
        foreach ($people->sortByDesc(fn ($u) => mb_strlen((string) $u->display_name)) as $u) { $n = self::plain((string) $u->display_name); if (str_contains($n, ' ') && preg_match($re = '/(?<![a-z0-9])' . preg_quote($n, '/') . '(?![a-z0-9])/', $rest)) { $who[$u->id] = $u; $rest = preg_replace($re, ' ', $rest, 1); } }

        // ---- where: the names of shops are taken out of the sentence too, so that they are never read as a person or as a word ("… Leaves") ----
        $shops = []; $all = DB::table('t_branches as b')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where(fn ($w) => $w->whereNull('b.f_active')->orWhere('b.f_active', 1))->get(['b.id', 'b.shop_name', 'b.shop_no', 'm.marketplace_short as mp']);
        foreach ($all->sortByDesc(fn ($s) => mb_strlen((string) $s->shop_name)) as $s) { $n = self::plain((string) $s->shop_name); if ($n === '') continue;
            foreach (array_filter([$n, strlen((string) $s->shop_no) >= 3 ? self::plain((string) $s->shop_no) : null]) as $x) if (preg_match($re = '/(?<![a-z0-9])' . preg_quote($x, '/') . '(?![a-z0-9])/', $rest)) { $shops[] = (int) $s->id; $rest = preg_replace($re, ' ', $rest, 1); continue 2; }
            $k = array_map([self::class, 'sound'], explode(' ', $n)); $w = preg_split('/\s+/', trim($rest)); $c = count($k); if ($c < 2 && strlen($k[0]) < 5) continue;
            for ($i = 0; $i + $c <= count($w); $i++) { $ok = true; foreach ($k as $j => $sd) if (! self::near(self::sound($w[$i + $j]), $sd)) { $ok = false; break; } if ($ok) { $shops[] = (int) $s->id; array_splice($w, $i, $c); $rest = ' ' . implode(' ', $w) . ' '; continue 2; } } }
        foreach ($all->pluck('mp')->filter()->unique() as $mp) if (preg_match($re = '/(?<![a-z0-9])(all|sab|sare|saare|tamam|every) (the )?' . preg_quote(self::plain($mp), '/') . '( shops?| dukan\w*)?(?![a-z0-9])/', $rest)) { $shops = array_merge($shops, $all->where('mp', $mp)->pluck('id')->map(fn ($i) => (int) $i)->all()); $rest = preg_replace($re, ' ', $rest); }
        $shops = array_values(array_unique($shops)); $names = fn (array $i) => implode(', ', array_slice($all->whereIn('id', $i)->pluck('shop_name')->all(), 0, 4)) . (count($i) > 4 ? ' and ' . (count($i) - 4) . ' more' : '');

        // ---- who ----
        $words = array_values(array_filter(preg_split('/\s+/', trim($rest)))); $used = [];
        $full = $people->sortByDesc(fn ($u) => mb_strlen((string) $u->display_name)); foreach ($full as $u) { if (isset($who[$u->id])) continue; $k = array_values(array_filter(array_map([self::class, 'sound'], explode(' ', self::plain((string) $u->display_name))))); $c = count($k); if ($c < 2) continue;
            for ($i = 0; $i + $c <= count($words); $i++) { if (array_intersect(range($i, $i + $c - 1), $used)) continue; $ok = true; foreach ($k as $j => $sd) if (! self::near(self::sound($words[$i + $j]), $sd)) $ok = false; if ($ok) { $who[$u->id] = $u; $used = array_merge($used, range($i, $i + $c - 1)); } } }
        $skip = '/^(ko|ka|ki|ke|se|sa|do|de|di|to|the|of|a|an|is|in|at|on|for|and|aur|or|na|no|ye|yeh|woh|only|sirf|look|looks|dekh\w*|can|may|make|give|take|away|access|job|shop|shops|dukan\w*|refunds?|stop|band|kar\w*|bana\w*|hata\w*|din|days?|week|hafte?|month|mahin\w*|ghant\w*|hours?|not|nahi|mat|sab|all|va|tl|work|works|full|none|as|with|add|new|naya|nai|remove|delete|export|money|stock|buying|selling|team|setup|partners?|manager|finance|accountant|sourcing|warehouse|like|jaisa|jaise|jesa|until|tak|par|pe|per|mein|main|hai|hain|ho|bhi|kya|sake|sakta|sakti|sakte|call|leave|leaves|login|se|wapas|kaam|kam)$/';
        foreach ($words as $i => $w) { if (in_array($i, $used, true) || preg_match($skip, $w) || strlen($sd = self::sound($w)) < 2) continue;
            $f = $people->filter(fn ($u) => array_filter(explode(' ', self::plain((string) $u->display_name)), fn ($p) => $p === $w || (self::near(self::sound($p), $sd) && (strlen($sd) > 2 || abs(strlen($p) - strlen($w)) <= 2)))); if (($e = $f->filter(fn ($u) => in_array($w, explode(' ', self::plain((string) $u->display_name)), true)))->count()) $f = $e;
            $f = $f->whereNotIn('id', array_keys($who)); if ($f->count() > 1 && $f->where('f_active', 1)->count() === 1) $f = $f->where('f_active', 1);
            if ($f->count() > 1) return $ask('Which one do you mean?', ['kind' => 'person', 'word' => $w, 'options' => $f->map(fn ($u) => ['id' => (int) $u->id, 'n' => (string) $u->display_name, 'text' => trim(preg_replace('/(?<![a-z0-9])' . preg_quote($w, '/') . '(?![a-z0-9])/', self::plain((string) $u->display_name), $t, 1))])->values()->all()]);
            if ($f->count() === 1) { $u = $f->first(); $who[$u->id] = $u; $used[] = $i; } }

        // ---- what ----
        $jobRe = implode('|', array_map(fn ($j) => preg_quote($j, '/'), array_keys(self::JOBS))); $roles = Perm::roles(); $job = null; $left = ' ' . implode(' ', array_values(array_diff_key($words, array_flip($used)))) . ' '; $whole = $t;
        foreach ($roles as $k => $r) if ($k !== 'OWNER' && empty($r['system']) && ! empty($r['active']) && ($n = self::plain((string) ($r['label'] ?? ''))) !== '' && str_contains($left, " $n ")) $job = (string) $k;
        if (! $job && preg_match('/(?<![a-z0-9])(' . $jobRe . ')s?(?![a-z0-9])/', $left, $m)) $job = self::JOBS[$m[1]];
        $everyJob = $job && preg_match('/(?<![a-z0-9])(all|sab|sare|saare|tamam|every) (the )?(' . $jobRe . ')s?(?![a-z0-9])/', $left); if (! $who && $everyJob) { foreach ($people->where('f_active', 1) as $u) if (($u->custom_role ?: $u->role_code) === $job) $who[$u->id] = $u; $job = null; }
        elseif (! $who && preg_match('/(?<![a-z0-9])(everybody|everyone|sab ko|sab log|sabko|sab se)(?![a-z0-9])/', $t)) foreach ($people->where('f_active', 1) as $u) $who[$u->id] = $u;

        $new = preg_match('/[a-z0-9._\-]+@[a-z0-9.\-]+\.[a-z]{2,}/', $t, $mail); if ($new && ! DB::table('t_users')->where('login_id', $mail[0])->exists()) { $w = preg_split('/\s+/', $raw); $nm = []; foreach ($w as $x) { if (preg_match('/^\p{Lu}\p{L}+$/u', $x) && ! preg_match('/^(add|give|make|new|va|tl|as|and|manager|finance)$/i', $x) && ! isset(self::JOBS[mb_strtolower($x)])) $nm[] = $x; elseif ($nm) break; }
            return ['ok' => true, 'say' => ['A new person' . ($job ? ' as ' . ($roles[$job]['label'] ?? $job) : '') . ($shops ? ', for ' . $names($shops) : '')], 'open' => ['what' => 'new', 'name' => implode(' ', array_slice($nm, 0, 3)), 'mail' => $mail[0], 'role' => $job, 'shops' => $shops]] + $out; }
        if (! $who) return $ask(trim($t) === '' ? 'Write what should change.' : 'I did not find the person. Write the name as it stands in the list.');

        $t = $left;      // from here only what is left beside the names counts
        $hours = 0; $numRe = implode('|', array_keys(self::NUM)); if (preg_match('/(?<![a-z0-9])(\d{1,3}|' . $numRe . ') ?(hours?|ghant\w*|days?|din|dino|dinon|weeks?|haft\w*|months?|mahin\w*)(?![a-z0-9])/', $t, $m)) { $n = is_numeric($m[1]) ? (int) $m[1] : self::NUM[$m[1]]; $hours = $n * (preg_match('/^(hour|ghant)/', $m[2]) ? 1 : (preg_match('/^(day|din)/', $m[2]) ? 24 : (preg_match('/^(week|haft)/', $m[2]) ? 168 : 720))); }
        $until = null; if (preg_match('/(?:until|till|upto) (\d{4}-\d\d-\d\d|\d{1,2} (?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*(?: \d{4})?)|(\d{1,2} (?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*(?: \d{4})?) tak/', $t, $m)) { $d = strtotime(trim($m[1] !== '' ? $m[1] : $m[2])); if ($d) { if ($d < strtotime('today')) $d = strtotime('+1 year', $d); $until = date('Y-m-d', $d); } }
        $take = $has('take away|taken away|take|remove|revoke|hata\w*|cheen\w*|chhin\w*|wapas( le\w*)?|vapas( le\w*)?|le lo|not|cannot|can\'t|nahi|nahin|mat|na|without') && ! $has('nahi hatana'); $one = count($who) === 1 ? reset($who) : null; $nm = implode(', ', array_map(fn ($u) => (string) $u->display_name, array_slice($who, 0, 4))) . (count($who) > 4 ? ' and ' . (count($who) - 4) . ' more' : '');

        if ($has('leaves|leave|left|chala gaya|chali gayi|chhod\w*|chhor\w*|chor diya|nikal do|nikaal do|naukri|fire|fired')) return $one ? ['ok' => true, 'say' => [$nm . ' leaves: the one list opens. Nothing is stopped until you press there.'], 'open' => ['what' => 'leave', 'id' => (int) $one->id]] + $out : $ask('One person at a time for leaving.');
        if ($has('stop|block|band kar\w*|band|rok do|rok') && ! $job && ! preg_match('/(' . implode('|', array_keys(self::FUN)) . ')/', $left)) return ['ok' => true, 'say' => ['Stop the login of ' . $nm . '. It asks once more first.'], 'open' => ['what' => 'stop', 'ids' => array_map('intval', array_keys($who))]] + $out;

        $fns = AccessDesk::functions(); $codes = []; $kinds = []; foreach (self::FUN as $re => $f) if (preg_match('/(?<![a-z0-9])(' . $re . ')(?![a-z0-9])/', $left)) { if ($f[0] === '#') $kinds[] = substr($f, 1); else foreach ($fns as $c => $x) if (str_contains(mb_strtolower($x[1]), $f)) $codes[] = $c; }
        $lv = null; if ($has('only looks?|look only|just look|sirf dekh\w*|sirf dikh\w*|srf dekh\w*|bas dekh\w*|view only')) $lv = 1; elseif ($has('none|kuch nahi|kuchh nahi|nothing')) $lv = 0; elseif ($has('full|pura|poora|puri|poori|sab kuch|mukammal|everything')) $lv = 3; elseif ($has('looks?|dekh\w*|view|see')) $lv = 1; elseif ($has('works?|kaam|kam')) $lv = 2;
        $areas = []; foreach (self::AREAS as $k => $re) if (preg_match('/(?<![a-z0-9])(' . $re . ')(?![a-z0-9])/', $left)) $areas[] = $k; if ($codes || $kinds) $areas = [];

        if ($hours && ($codes || $job) && ! $take) { if (! $one) return $ask('More for a while is given to one person at a time.');
            if (count($codes) > 1 && ! $job) return $ask('Which of these?', ['kind' => 'right', 'one' => true, 'id' => (int) $one->id, 'hours' => $hours, 'options' => array_map(fn ($c) => ['id' => $c, 'n' => $fns[$c][1]], array_slice($codes, 0, 10))]);
            return ['ok' => true, 'say' => [$nm . ', for ' . ($hours < 24 ? "$hours hours" : ($hours / 24) . ' day' . ($hours === 24 ? '' : 's')) . ': ' . ($job ? 'everything a ' . ($roles[$job]['label'] ?? $job) . ' may' : $fns[$codes[0]][1])], 'open' => ['what' => 'more', 'id' => (int) $one->id, 'kind' => $job ? 'ROLE' : 'RIGHT', 'value' => $job ?: $codes[0], 'hours' => $hours]] + $out; }
        if (count($codes) > 1 && ! $has('all|sab|sare|har|every')) return $ask('Which of these?', ['kind' => 'right', 'ids' => array_map('intval', array_keys($who)), 'on' => ! $take, 'options' => array_map(fn ($c) => ['id' => $c, 'n' => $fns[$c][1]], array_slice($codes, 0, 12))]);

        $co = null; foreach (DB::table('t_enterprise')->where('f_active', 1)->get(['id', 'ent_name']) as $e) if (($n = self::plain((string) $e->ent_name)) !== '' && str_contains($whole, " $n ")) $co = $e;
        $say = []; $ch = []; foreach ($who as $id => $u) { $c = [];
            if ($job && ! $take) { if ($co && (int) $co->id !== (int) DB::table('t_users')->where('id', $id)->value('fk_id_ent')) $c['jobs'] = [(int) $co->id => $job]; elseif (($u->custom_role ?: $u->role_code) !== $job) $c['role'] = $job; }
            if ($shops) { $cur = DB::table('mo_user_scopes')->where('user_id', $id)->where('kind', 'SHOP')->pluck('ref_id')->map(fn ($x) => (int) $x)->all(); $lk = ShopLevel::look((object) ['id' => $id, 'role_code' => $u->role_code, 'custom_role' => $u->custom_role]);
                if ($lv === 1 && ! $areas) { $c['look'] = array_values(array_unique(array_merge($lk, $shops))); $c['add'] = $shops; }
                elseif ($take) $c['scopes'] = ['SHOP' => array_values(array_diff($cur, $shops))];
                else { $c['add'] = $shops; if ($has('only|sirf|srf') && ! $areas) $c['only'] = true; if (array_intersect($lk, $shops)) $c['look'] = array_values(array_diff($lk, $shops)); } }
            elseif ($lv === 1 && ! $areas && ! $codes && ! $kinds) $c['view_only'] = ! $take;
            foreach ($areas as $a) $c['levels'][$a] = $take && $lv === null ? 0 : ($lv ?? 2);
            foreach ($codes as $x) $c['rights'][$x] = ! $take; foreach ($kinds as $k) $c['kind'][$k] = ! $take;
            if ($until) $c['until'] = $until; elseif ($hours && ! $c) $c['until'] = date('Y-m-d', time() + $hours * 3600);
            if ($c) $ch[$id] = $c; }
        if (! $ch) return $job && ! $take ? $ask($nm . ' has this job already.') : $ask('I know who (' . $nm . '), but not what should change. For example: "' . strtok((string) reset($who)->display_name, ' ') . ' may refund", "only looks", "VA of …".');
        $L = AccessDesk::LEVELS; $c = reset($ch); if (isset($c['role'])) $say[] = 'job ' . ($roles[$job]['label'] ?? $job); if (isset($c['jobs'])) $say[] = 'in ' . $co->ent_name . ' the job ' . ($roles[$job]['label'] ?? $job); if (isset($c['look']) && $lv === 1) $say[] = 'only looks at ' . $names($shops); elseif (isset($c['add'])) $say[] = (isset($c['only']) ? 'only ' : 'also ') . $names($shops); elseif ($shops) $say[] = 'no longer ' . $names($shops);
        if (isset($c['view_only'])) $say[] = $c['view_only'] ? 'only looks, everywhere' : 'may save again'; foreach ($c['levels'] ?? [] as $a => $l) $say[] = AccessDesk::AREA_NAMES[$a][0] . ': ' . $L[$l]; foreach ($c['rights'] ?? [] as $x => $on) $say[] = ($on ? 'may: ' : 'may not: ') . $fns[$x][1]; foreach ($c['kind'] ?? [] as $k => $on) $say[] = ($on ? 'may ' : 'may not ') . ['export' => 'download', 'delete' => 'delete', 'money' => 'see money amounts'][$k]; if (isset($c['until'])) $say[] = 'ends on ' . $c['until'];
        return ['ok' => true, 'say' => [$nm . ': ' . implode('; ', $say)], 'changes' => (object) $ch] + $out;
    }
}
