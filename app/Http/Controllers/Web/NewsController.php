<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\NewsArticle;
use App\Models\NewsArticleView;
use App\Models\NewsCategory;
use App\Models\NewsComment;
use App\Models\NewsTag;
use App\Support\HeadingAnchors;
use App\Support\HtmlSanitizer;
use App\Support\SafeMarkdown;
use App\Support\Seo;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use League\CommonMark\MarkdownConverter;

class NewsController extends Controller
{
    /** Columns needed for news cards/lists — omits heavy `body` TEXT column. */
    private const CARD_COLUMNS = [
        'id', 'title', 'slug', 'excerpt', 'featured_image', 'category_id',
        'author_id', 'reading_time', 'views', 'is_pinned', 'is_featured',
        'status', 'published_at',
    ];

    private MarkdownConverter $markdown;

    public function __construct()
    {
        // The site-wide converter, so the article renders like the editor's preview.
        $this->markdown = SafeMarkdown::converter();
    }

    public function index(Request $request): \Inertia\Response
    {
        $query = NewsArticle::published()
            ->select(self::CARD_COLUMNS)
            ->with(['category:id,name,slug,color', 'author:id,name,avatar', 'tags:id,name,slug'])
            ->orderByDesc('is_pinned')
            ->orderByDesc('published_at');

        if ($request->filled('category')) {
            $query->whereHas('category', fn ($q) => $q->where('slug', $request->category));
        }

        if ($request->filled('tag')) {
            $query->whereHas('tags', fn ($q) => $q->where('slug', $request->tag));
        }

        if ($request->filled('q')) {
            // % and _ are wildcards to LIKE, so a search for "100%" or "a_b"
            // silently matched far more than the reader asked for. The ESCAPE
            // clause is spelled out because only MySQL assumes a backslash —
            // SQLite and Postgres treat it as an ordinary character without it.
            $like = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';

            $query->where(fn ($q) => $q
                ->whereRaw("title LIKE ? ESCAPE '\\'", [$like])
                ->orWhereRaw("excerpt LIKE ? ESCAPE '\\'", [$like])
            );
        }

        return Inertia::render('Web/News/Index', [
            'articles' => $query->paginate(12)->withQueryString()->through(fn (NewsArticle $a) => $this->articleCard($a)),
            // Aliased: withCount('publishedArticles') names the column
            // published_articles_count, so the page's articles_count read back
            // undefined and every category pill showed a blank count.
            'categories' => NewsCategory::withCount('publishedArticles as articles_count')
                ->orderBy('sort_order')
                ->get(['id', 'name', 'slug', 'color', 'icon']),
            'featuredArticles' => NewsArticle::published()
                ->select(self::CARD_COLUMNS)
                ->where('is_featured', true)
                ->with(['category:id,name,slug,color', 'author:id,name,avatar'])
                ->orderByDesc('published_at')
                ->limit(3)
                ->get()
                ->map(fn ($a) => $this->articleCard($a)),
            'currentCategory' => $request->category,
            // The heading printed the raw slug from the query string. These
            // params predate the dedicated /news/category and /news/tag pages
            // and still answer inbound links, so they resolve to a real name.
            'currentCategoryName' => $request->filled('category')
                ? NewsCategory::where('slug', $request->category)->value('name')
                : null,
            'currentTag' => $request->tag,
            'search' => $request->q,
            'canonical' => Seo::canonical('/news'),
        ]);
    }

    public function show(Request $request, NewsArticle $article): \Inertia\Response
    {
        if (! $article->isPublished()) {
            abort(404);
        }

        $article->load(['category', 'author', 'tags']);

        $this->recordView($request, $article);

        // Cache the sanitized HTML + headings keyed by updated_at so HTMLPurifier
        // and CommonMark don't re-run on every single article page load.
        $renderCacheKey = 'news.rendered.'.$article->id.'.'.($article->updated_at?->getTimestamp() ?? 0);
        /** @var array{html: string, headings: array<int, array{id: string, text: string, level: int}>} $rendered */
        $rendered = Cache::remember($renderCacheKey, 3600, function () use ($article): array {
            $html = match ($article->format) {
                'html' => HtmlSanitizer::clean((string) $article->body),
                default => $this->markdown->convert((string) $article->body)->getContent(),
            };

            return HeadingAnchors::add($html);
        });
        $body = $rendered['html'];
        $headings = $rendered['headings'];

        $comments = $article->comments()
            ->with('user:id,username,name,avatar')
            ->latest()
            ->paginate(20, ['*'], 'comments_page');

        $related = NewsArticle::published()
            ->select(self::CARD_COLUMNS)
            ->where('id', '!=', $article->id)
            ->where('category_id', $article->category_id)
            ->with(['category:id,name,slug,color', 'author:id,name,avatar'])
            ->orderByDesc('published_at')
            ->limit(3)
            ->get()
            ->map(fn ($a) => $this->articleCard($a));

        $prev = NewsArticle::published()
            ->where('published_at', '<', $article->published_at)
            ->orderByDesc('published_at')
            ->first(['id', 'title', 'slug']);

        $next = NewsArticle::published()
            ->where('published_at', '>', $article->published_at)
            ->orderBy('published_at')
            ->first(['id', 'title', 'slug']);

        return Inertia::render('Web/News/Show', [
            'article' => [
                'id' => $article->id,
                'title' => $article->title,
                'slug' => $article->slug,
                'excerpt' => $article->excerpt,
                'body' => $body,
                'headings' => $headings,
                'format' => $article->format,
                // Counted from the text, not the markup. The page derived this
                // in JS from the HTML, so every tag inflated the total.
                'word_count' => str_word_count(strip_tags($body)),
                'featured_image_url' => $article->featured_image_url,
                'status' => $article->status,
                'is_pinned' => $article->is_pinned,
                'is_featured' => $article->is_featured,
                'reading_time' => $article->reading_time,
                'views' => $article->views,
                'published_at' => $article->published_at?->format('d M Y'),
                'published_at_iso' => $article->published_at?->toIso8601String(),
                'category' => $article->category?->only(['id', 'name', 'slug', 'color']),
                'author' => [
                    'id' => $article->author->id,
                    'name' => $article->author->name,
                    'username' => $article->author->username,
                    'avatar' => $article->author->avatar,
                ],
                'tags' => $article->tags->map->only(['id', 'name', 'slug']),
                'meta_title' => $article->meta_title ?: $article->title,
                'meta_description' => $article->meta_description ?: $article->excerpt,
                'og_image_url' => $article->og_image_url,
                'canonical' => Seo::canonical('/news/'.$article->slug),
            ],
            'related' => $related,
            'prev' => $prev,
            'next' => $next,
            // Paginated: every comment on the article used to be serialised
            // into the page payload, so a busy article shipped thousands of
            // them on first paint.
            'comments' => [
                'data' => $comments->through(fn (NewsComment $c) => [
                    'id' => $c->id,
                    'body' => $c->body,
                    // ISO, so the page can render it in the reader's language;
                    // diffForHumans() here was always English.
                    'created_at_iso' => $c->created_at->toIso8601String(),
                    'is_mine' => auth()->id() === $c->user_id,
                    'can_delete' => auth()->id() === $c->user_id || (bool) auth()->user()?->is_admin,
                    'user' => [
                        'username' => $c->user->username,
                        'name' => $c->user->name,
                        'avatar' => $c->user->avatar,
                    ],
                ])->items(),
                'current_page' => $comments->currentPage(),
                'last_page' => $comments->lastPage(),
                'total' => $comments->total(),
            ],
        ]);
    }

    public function category(Request $request, NewsCategory $category): \Inertia\Response
    {
        $articles = NewsArticle::published()
            ->select(self::CARD_COLUMNS)
            ->where('category_id', $category->id)
            ->with(['category:id,name,slug,color', 'author:id,name,avatar', 'tags:id,name,slug'])
            ->orderByDesc('is_pinned')
            ->orderByDesc('published_at')
            ->paginate(12)
            ->withQueryString()
            ->through(fn (NewsArticle $a) => $this->articleCard($a));

        return Inertia::render('Web/News/Category', [
            'category' => $category->only(['id', 'name', 'slug', 'description', 'color', 'icon', 'meta_title', 'meta_description']),
            'articles' => $articles,
            'canonical' => Seo::canonical('/news/category/'.$category->slug),
        ]);
    }

    public function tag(Request $request, NewsTag $tag): \Inertia\Response
    {
        $articles = NewsArticle::published()
            ->select(self::CARD_COLUMNS)
            ->whereHas('tags', fn ($q) => $q->where('news_tags.id', $tag->id))
            ->with(['category:id,name,slug,color', 'author:id,name,avatar', 'tags:id,name,slug'])
            ->orderByDesc('published_at')
            ->paginate(12)
            ->withQueryString()
            ->through(fn (NewsArticle $a) => $this->articleCard($a));

        return Inertia::render('Web/News/Tag', [
            'tag' => $tag->only(['id', 'name', 'slug']),
            'articles' => $articles,
            'canonical' => Seo::canonical('/news/tag/'.$tag->slug),
        ]);
    }

    public function feed(): Response
    {
        $locale = app()->getLocale();
        $xml = Cache::remember('news.rss.'.$locale, 300, function () use ($locale): string {
            $articles = NewsArticle::published()
                ->select(['id', 'title', 'slug', 'excerpt', 'category_id', 'published_at'])
                ->with('category:id,name')
                ->orderByDesc('published_at')
                ->limit(20)
                ->get();

            $appName = config('app.name');
            $siteUrl = Seo::canonical('/');
            $feedUrl = Seo::canonical('/news/feed.xml');

            $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
            $xml .= '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/">'."\n";
            $xml .= "<channel>\n";
            $xml .= '  <title>'.e($appName)." News</title>\n";
            $xml .= '  <link>'.e($siteUrl)."</link>\n";
            $xml .= '  <description>Latest news from '.e($appName)."</description>\n";
            $xml .= '  <language>'.e(str_replace('_', '-', $locale))."</language>\n";
            $xml .= '  <lastBuildDate>'.($articles->first()?->published_at?->format('r') ?? now()->format('r'))."</lastBuildDate>\n";
            $xml .= '  <atom:link href="'.e($feedUrl).'" rel="self" type="application/rss+xml"/>'."\n";

            foreach ($articles as $a) {
                $url = Seo::canonical('/news/'.$a->slug);
                $xml .= "  <item>\n";
                $xml .= '    <title>'.e($a->title)."</title>\n";
                $xml .= '    <link>'.e($url)."</link>\n";
                $xml .= '    <guid isPermaLink="true">'.e($url)."</guid>\n";
                $xml .= '    <pubDate>'.$a->published_at->format('r')."</pubDate>\n";
                if ($a->category) {
                    $xml .= '    <category>'.e($a->category->name)."</category>\n";
                }
                if ($a->excerpt) {
                    $xml .= '    <description>'.e($a->excerpt)."</description>\n";
                }
                $xml .= "  </item>\n";
            }

            return $xml."</channel>\n</rss>";
        });

        return response($xml, 200, ['Content-Type' => 'application/rss+xml; charset=UTF-8']);
    }

    /** @return array<string, mixed> */
    private function articleCard(NewsArticle $a): array
    {
        return [
            'id' => $a->id,
            'title' => $a->title,
            'slug' => $a->slug,
            'excerpt' => $a->excerpt,
            'featured_image_url' => $a->featured_image_url,
            'reading_time' => $a->reading_time,
            'views' => $a->views,
            'is_pinned' => $a->is_pinned,
            'is_featured' => $a->is_featured,
            'published_at' => $a->published_at?->format('d M Y'),
            'published_at_iso' => $a->published_at?->toIso8601String(),
            'category' => $a->category?->only(['id', 'name', 'slug', 'color']),
            'author' => ['id' => $a->author->id, 'name' => $a->author->name, 'avatar' => $a->author->avatar],
            'tags' => $a->relationLoaded('tags') ? $a->tags->map->only(['id', 'name', 'slug']) : [],
        ];
    }

    private function recordView(Request $request, NewsArticle $article): void
    {
        $userId = $request->user()?->id;
        $ip = $request->ip();

        $alreadyViewed = NewsArticleView::where('article_id', $article->id)
            ->where(fn ($q) => $userId
                ? $q->where('user_id', $userId)
                : $q->where('ip', $ip)->whereNull('user_id')
            )
            ->where('viewed_at', '>=', now()->subHours(6))
            ->exists();

        if (! $alreadyViewed) {
            NewsArticleView::create([
                'article_id' => $article->id,
                'user_id' => $userId,
                'ip' => $ip,
                'user_agent' => substr($request->userAgent() ?? '', 0, 255),
                'viewed_at' => now(),
            ]);

            $article->increment('views');
        }
    }
}
