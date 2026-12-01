<?php

namespace App\Support;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use League\CommonMark\MarkdownConverter;

/**
 * Markdown from admins and page blocks, rendered with raw HTML stripped and
 * unsafe links (javascript:, data:) removed.
 *
 * Every markdown body on the site goes through this one converter, set up
 * like the admin editor's preview (marked with gfm + breaks): GitHub-flavoured
 * tables, strikethrough and autolinks, and a single newline is a line break.
 * Plain CommonMark joined those lines into one paragraph, so an article that
 * looked right in the editor came out as a wall of text.
 */
final class SafeMarkdown
{
    private static ?MarkdownConverter $converter = null;

    public static function converter(): MarkdownConverter
    {
        return self::$converter ??= new GithubFlavoredMarkdownConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'renderer' => ['soft_break' => "<br>\n"],
        ]);
    }

    public static function toHtml(string $markdown): string
    {
        if (trim($markdown) === '') {
            return '';
        }

        return (string) self::converter()->convert($markdown);
    }
}
