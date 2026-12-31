<?php

use App\Models\LegalPage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The cookie and privacy pages now describe whichever analytics provider is
 * switched on through {analytics_*} placeholders. Only the exact default
 * lines are swapped, so wording the owner wrote is left alone.
 */
return new class extends Migration
{
    private const REPLACEMENTS = [
        'privacy' => [
            '- **Visitor statistics**: if the site uses Plausible or Umami, they count visits without cookies and without storing your IP address.' => '{analytics_privacy}',
        ],
        'cookies' => [
            'only uses cookies the site needs to work. We do not use advertising or tracking cookies, so we do not ask for cookie consent.' => 'uses the cookies the site needs to work. {analytics_summary}',
            "| Up to 400 days, or until you sign out |\n" => "| Up to 400 days, or until you sign out |\n{analytics_cookies}\n",
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('legal_pages')) {
            return;
        }

        foreach (self::REPLACEMENTS as $slug => $pairs) {
            $page = LegalPage::where('slug', $slug)->first();
            if ($page === null || str_contains((string) $page->content, '{analytics_')) {
                continue;
            }

            $content = strtr(str_replace("\r\n", "\n", (string) $page->content), $pairs);
            if ($content !== str_replace("\r\n", "\n", (string) $page->content)) {
                $page->update(['content' => $content]);
            }
        }
    }

    public function down(): void
    {
        // The placeholders render the same text as before while analytics is off.
    }
};
