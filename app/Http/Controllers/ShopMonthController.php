<?php

namespace App\Http\Controllers;

use App\Services\Context;
use App\Services\Perm;
use App\Services\ShopMonth;
use Illuminate\Http\Request;

/** Phase 12: the shop month file – papers, money, ratios, watch checks, the PDF pack and the shop's history. Seeing = Month close SEE, changing = Month close RUN. */
class ShopMonthController extends Controller
{
    private function run(callable $fn)
    {
        try { return $fn(); }
        catch (\Illuminate\Database\QueryException $e) { if ($big = \App\Services\ErrorPages::tooBig($e)) return $big; report($e); return response()->json(['message' => 'Something went wrong on our side. Nothing was saved. The details are in the system log.'], 500); }
        catch (\InvalidArgumentException|\RuntimeException $e) { return response()->json(['message' => $e->getMessage(), 'errors' => ['_form' => [$e->getMessage()]]], 422); }
    }

    private function ent(): int { return (int) Context::ent(); }

    public function overview(Request $r)
    {
        Perm::need($r->user(), 'close.SEE'); $d = ShopMonth::overview($this->ent(), 6);
        /* owner 10-12 02:34: on the one filter engine – red watch checks, papers missing, words (shop name) */
        $num = fn ($s, $k) => array_sum(array_map(fn ($c) => (int) ($c[$k] ?? 0), (array) ($s->cells ?? [])));
        [$rows, $d['filters']] = \App\Services\RowFilters::apply(collect($d['shops'])->map(fn ($x) => (object) $x), $r->query(), [
            'red' => ['Watch checks', fn ($x) => $num($x, 'red') > 0 ? 'red' : 'ok', fn ($x) => $num($x, 'red') > 0 ? 'Has red checks' : 'No red checks'],
            'docs' => ['Papers', fn ($x) => $num($x, 'docs_missing') > 0 ? 'missing' : 'ok', fn ($x) => $num($x, 'docs_missing') > 0 ? 'Papers missing' : 'Papers complete'],
        ], ['name']);
        $d['shops'] = $rows->map(fn ($x) => (array) $x)->all();
        return $d;
    }

    public function page(Request $r, int $shop, string $month)
    {
        Perm::need($r->user(), 'close.SEE');
        return $this->run(fn () => ShopMonth::page($this->ent(), $shop, $month) + ['can' => Perm::has($r->user(), 'close.RUN')]);
    }

    public function history(Request $r, int $shop) { Perm::need($r->user(), 'close.SEE'); return $this->run(fn () => ShopMonth::history($this->ent(), $shop)); }

    public function upload(Request $r, int $shop, string $month)
    {
        Perm::need($r->user(), 'close.RUN');
        $r->validate(['kind' => 'required|string|max:30', 'file' => 'required|file|max:15360', 'note' => 'nullable|string|max:255']);
        return $this->run(fn () => ['docs' => ShopMonth::upload($this->ent(), $shop, $month, (string) $r->input('kind'), $r->file('file'), $r->input('note'), (int) $r->user()->id), 'message' => 'Paper kept on the shop month file.']);
    }

    public function removeDoc(Request $r, int $id)
    {
        Perm::need($r->user(), 'close.RUN');
        return $this->run(fn () => ['docs' => ShopMonth::removeDoc($this->ent(), $id, (string) $r->input('reason', '')), 'message' => 'Taken off the list (kept in the history).']);
    }

    public function doc(Request $r, int $id)
    {
        Perm::need($r->user(), 'close.SEE');
        try { [$path, $name] = ShopMonth::docFile($this->ent(), $id); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 404); }
        return response()->file($path, ['Content-Disposition' => 'inline; filename="' . addslashes($name) . '"']);
    }

    public function fixed(Request $r, int $shop)
    {
        Perm::need($r->user(), 'close.RUN');
        $d = $r->validate(['monthly_rent' => 'nullable|numeric|min:0', 'handling_per_order' => 'nullable|numeric|min:0', 'handling_monthly' => 'nullable|numeric|min:0']);
        return $this->run(function () use ($shop, $d) { ShopMonth::setFixed($this->ent(), $shop, $d); return ['message' => 'Rent and handling of the shop saved.']; });
    }

    public function book(Request $r, int $shop, string $month)
    {
        Perm::need($r->user(), 'close.RUN');
        $d = $r->validate(['code' => 'required|in:SHOP_RENT,HANDLING', 'bank' => 'required|integer']);
        return $this->run(fn () => ShopMonth::book($this->ent(), $shop, $month, $d['code'], (int) $d['bank']) + ['message' => 'Booked as an expense of the shop.']);
    }

    public function pdf(Request $r, int $shop, string $month)
    {
        Perm::need($r->user(), 'close.SEE');
        try { [$bytes, $name] = ShopMonth::pdf($this->ent(), $shop, $month); } catch (\InvalidArgumentException $e) { return response()->json(['message' => $e->getMessage()], 422); }
        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="' . $name . '"']);
    }
}
