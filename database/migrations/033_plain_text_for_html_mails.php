<?php

/**
 * Migration 033: text version for HTML-only mails
 *
 * Search, previews and quoting use emails.body_plain. Mails that came
 * without a text part get one derived from the (already sanitized) HTML.
 */

declare(strict_types=1);

use CiInbox\Modules\Imap\Sanitizer\HtmlSanitizer;
use Illuminate\Database\Capsule\Manager as Capsule;

return new class {
    public function up(): void
    {
        $sanitizer = null;
        Capsule::table('emails')
            ->whereNull('body_plain')
            ->whereNotNull('body_html')
            ->orderBy('id')
            ->chunkById(200, function ($emails) use (&$sanitizer) {
                $sanitizer ??= new HtmlSanitizer();
                foreach ($emails as $email) {
                    $text = trim($sanitizer->toPlainText((string) $email->body_html));
                    if ($text !== '') {
                        Capsule::table('emails')->where('id', $email->id)->update(['body_plain' => $text]);
                    }
                }
            });
    }
};
