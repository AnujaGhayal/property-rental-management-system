<?php

namespace App\Filament\Support;

use App\Models\Attachment;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/** Small shared helpers for the staff / property / rental resources. */
final class ToolsKit
{
    /** Superadmin always; Admin only with the named permission. */
    public static function can(string $permission, ?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user && ($user->isSuperadmin() || ($user->isAdmin() && $user->can($permission)));
    }

    /** Show the messages of a service ValidationException as one danger notification. */
    public static function notifyInvalid(ValidationException $e, string $title = 'Could not complete the action'): void
    {
        Notification::make()->danger()->title($title)->body(collect($e->errors())->flatten()->implode("\n"))->persistent()->send();
    }

    /** Re-key a ValidationException so its messages appear on the form fields (state path "data.*"). */
    public static function onForm(ValidationException $e, array $map = []): ValidationException
    {
        $out = [];
        foreach ($e->errors() as $key => $messages) {
            $out['data.'.($map[$key] ?? $key)] = $messages;
        }

        return ValidationException::withMessages($out);
    }

    public static function money(string|int|float|null $v): string
    {
        return \App\Support\Money::format($v);
    }

    public static function html(string $text, string $tone = 'info'): HtmlString
    {
        $cls = ['info' => 'bg-sky-50 text-sky-900 border-sky-200', 'warning' => 'bg-amber-50 text-amber-900 border-amber-200', 'danger' => 'bg-red-50 text-red-900 border-red-200'][$tone] ?? '';

        return new HtmlString('<div class="rounded-lg border p-3 text-sm '.$cls.'">'.e($text).'</div>');
    }

    /** @param array<string, mixed> $rows label => value (HtmlString passes through, everything else is escaped) */
    public static function kv(array $rows): HtmlString
    {
        $html = '<dl class="grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2 text-sm">';
        foreach ($rows as $label => $value) {
            $v = $value instanceof HtmlString ? (string) $value : e((string) ($value === null || $value === '' ? '—' : $value));
            $html .= '<div><dt class="text-gray-500 dark:text-gray-400">'.e($label).'</dt><dd class="font-medium text-gray-950 dark:text-white">'.$v.'</dd></div>';
        }

        return new HtmlString($html.'</dl>');
    }

    public static function attachmentLinks($attachments): HtmlString
    {
        if ($attachments->isEmpty()) {
            return new HtmlString('<span class="text-sm text-gray-500">No documents attached.</span>');
        }

        return new HtmlString('<ul class="list-disc ps-5 text-sm">'.$attachments->map(fn (Attachment $a) => '<li><a class="text-primary-600 underline" target="_blank" rel="noopener" href="'.e(route('attachments.show', $a)).'">'
            .e($a->title ?: $a->original_name).'</a> <span class="text-gray-500">('.e($a->collection).')</span></li>')->implode('').'</ul>');
    }
}
