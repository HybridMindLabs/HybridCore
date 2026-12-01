<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Services\Extensions\Registries\PageBlockRegistry;
use App\Support\HtmlSanitizer;
use App\Support\SafeMarkdown;
use App\Support\Seo;
use Inertia\Inertia;
use Inertia\Response;
use League\CommonMark\MarkdownConverter;

class PageController extends Controller
{
    private MarkdownConverter $markdown;

    public function __construct()
    {
        $this->markdown = SafeMarkdown::converter();
    }

    public function show(string $slug, PageBlockRegistry $blocks): Response
    {
        $page = Page::published()->where('slug', $slug)->firstOrFail();

        $body = match ($page->format) {
            'blocks' => null,
            'html' => $page->body ? HtmlSanitizer::clean($this->substitutePlaceholders($page->body)) : null,
            default => $page->body ? $this->renderMarkdown($page->body) : null,
        };

        return Inertia::render('Web/Page', [
            'page' => [
                'title' => $page->title,
                'body' => $body,
                'layout' => $page->layout ?? 'default',
                'format' => $page->format ?? 'markdown',
                'blocks' => $page->format === 'blocks' ? $blocks->render($page->blocks ?? []) : [],
            ],
            'seo' => Seo::forPage($page),
        ]);
    }

    private function renderMarkdown(string $content): string
    {
        return (string) $this->markdown->convert($this->substitutePlaceholders($content));
    }

    private function substitutePlaceholders(string $content): string
    {
        return str_replace(
            ['{site_name}', '{contact_email}'],
            [config('app.name', 'HybridCore'), config('app.contact_email', '')],
            $content
        );
    }
}
