<?php

namespace App\Filament\Support;

use App\Models\Attachment;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/** Tiny HTML builders for read-only summaries inside Filament schemas. Everything dynamic is escaped. */
class Ui
{
    /** @param array<string, mixed> $rows label => value (strings are escaped; HtmlString is passed through) */
    public static function kv(array $rows): HtmlString
    {
        $html = '<dl class="grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2 text-sm">';
        foreach ($rows as $label => $value) {
            $v = $value instanceof HtmlString ? (string) $value : e((string) ($value === null || $value === '' ? '—' : $value));
            $html .= '<div><dt class="text-gray-500 dark:text-gray-400">'.e($label).'</dt><dd class="font-medium text-gray-950 dark:text-white">'.$v.'</dd></div>';
        }
        return new HtmlString($html.'</dl>');
    }

    /** @param array<int, array{0:string,1:string,2?:string|null}> $events [when, title, detail] */
    public static function timeline(array $events): HtmlString
    {
        $html = '<ol class="space-y-3 border-s border-gray-300 dark:border-gray-600 ps-4 text-sm">';
        foreach ($events as $e) {
            $html .= '<li><div class="text-xs text-gray-500">'.e($e[0]).'</div><div class="font-medium">'.e($e[1]).'</div>'
                .(! empty($e[2]) ? '<div class="text-gray-600 dark:text-gray-300 whitespace-pre-line">'.e($e[2]).'</div>' : '').'</li>';
        }
        return new HtmlString($html.'</ol>');
    }

    /** @param array<int, array<string,mixed>> $rows instalment preview rows from InstalmentCalculator */
    public static function schedule(array $rows): HtmlString
    {
        $html = '<div class="space-y-3">';
        foreach ($rows as $r) {
            $html .= '<article class="rounded-xl border border-gray-200 p-4 dark:border-gray-700">'
                .'<h3 class="mb-3 font-semibold">Instalment '.e($r['sequence']).'</h3>'
                .'<dl class="grid grid-cols-1 gap-3 text-sm">'
                .'<div><dt class="text-gray-500 dark:text-gray-400">Due date</dt><dd class="mt-1 font-medium">'.e(\Carbon\Carbon::parse($r['due_date'])->format('d M Y')).'</dd></div>'
                .'<div><dt class="text-gray-500 dark:text-gray-400">Amount</dt><dd class="mt-1 font-medium">'.e(Money::format($r['amount'])).'</dd></div>'
                .'</dl></article>';
        }
        $total = collect($rows)->sum(fn ($r) => Money::toCents($r['amount']));
        return new HtmlString($html.'<div class="flex items-center justify-between rounded-xl bg-gray-50 px-4 py-3 font-semibold dark:bg-white/5">'
            .'<span>Total</span><span>'.e(Money::format(Money::fromCents($total))).'</span></div></div>');
    }

    public static function attachments(Model $model, ?string $collection = null): HtmlString
    {
        $items = $model->attachments()->when($collection, fn ($q) => $q->where('collection', $collection))->get();
        if ($items->isEmpty()) return new HtmlString('<span class="text-sm text-gray-500">No documents attached.</span>');
        return new HtmlString('<ul class="list-disc ps-5 text-sm">'.$items->map(fn (Attachment $a) => '<li><a class="text-primary-600 underline" target="_blank" rel="noopener" href="'.e(route('attachments.show', $a)).'">'.e($a->title ?: $a->original_name).'</a> <span class="text-gray-500">('.e($a->collection).')</span></li>')->implode('').'</ul>');
    }

    public static function note(string $text, string $tone = 'info'): HtmlString
    {
        $cls = ['info' => 'bg-sky-50 text-sky-900 border-sky-200', 'warning' => 'bg-amber-50 text-amber-900 border-amber-200', 'danger' => 'bg-red-50 text-red-900 border-red-200'][$tone] ?? '';
        return new HtmlString('<div class="rounded-lg border p-3 text-sm '.$cls.'">'.e($text).'</div>');
    }
}
