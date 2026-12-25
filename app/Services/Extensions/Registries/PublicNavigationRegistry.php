<?php

namespace App\Services\Extensions\Registries;

/**
 * Collects PUBLIC (site header) navigation items from core and enabled
 * extensions. Rendered in the public layout's main nav, alongside the built-in
 * links (Home, Servers, …).
 *
 * Extensions register a link from their service provider's boot():
 *
 *   $registry->publicNavigation()->register(
 *       label: 'vote::messages.nav',
 *       route: 'vote.index',
 *       icon: 'ThumbsUp',
 *       sort: 60,
 *       group: PublicNavigationRegistry::GROUP_SERVERS,
 *   );
 *
 * A link with a group sits in that group's dropdown next to the core links of
 * the same kind; without one it stands on its own in the bar.
 */
class PublicNavigationRegistry
{
    public const GROUP_SERVERS = 'servers';

    public const GROUP_COMMUNITY = 'community';

    public const GROUP_INFO = 'info';

    public const GROUPS = [self::GROUP_SERVERS, self::GROUP_COMMUNITY, self::GROUP_INFO];

    /**
     * Where the official extensions' links belong when they do not say, so
     * the header is grouped without a release of every extension.
     */
    private const DEFAULT_GROUPS = [
        'hybridguard.bans' => self::GROUP_SERVERS,
        'stats.hof' => self::GROUP_SERVERS,
        'vote.index' => self::GROUP_SERVERS,
        'forum.categories.index' => self::GROUP_COMMUNITY,
        'giveaways.index' => self::GROUP_COMMUNITY,
        'tournaments.index' => self::GROUP_COMMUNITY,
        'staff.index' => self::GROUP_COMMUNITY,
        'faq.index' => self::GROUP_INFO,
        'knowledgebase.index' => self::GROUP_INFO,
    ];

    /** @var array<int, array<string, mixed>> */
    private array $items = [];

    /**
     * @param  string  $label  Display label (translation key or literal)
     * @param  string  $route  Named route (must exist to be shown)
     * @param  string  $icon  Lucide icon name (e.g. "ThumbsUp")
     * @param  int  $sort  Sort order (lower first)
     * @param  string|null  $permission  Permission slug required to see the item; null = everyone
     * @param  string|null  $group  One of GROUPS to sit in that dropdown; null = its own link in the bar
     * @param  string|null  $description  One short line under the label in dropdowns (translation key or literal)
     */
    public function register(
        string $label,
        string $route,
        string $icon = 'Link',
        int $sort = 100,
        ?string $permission = null,
        ?string $group = null,
        ?string $description = null,
    ): void {
        $group ??= self::DEFAULT_GROUPS[$route] ?? null;

        $this->items[] = [
            'label' => $label,
            'route' => $route,
            'icon' => $icon,
            'sort' => $sort,
            'permission' => $permission,
            'group' => in_array($group, self::GROUPS, true) ? $group : null,
            'description' => $description,
        ];
    }

    /**
     * The line under a link in a dropdown: its own, or core's for the official
     * extensions (navigation.desc.{route with dots as underscores}).
     *
     * @param  array<string, mixed>  $item
     */
    private function describe(array $item): ?string
    {
        if ($item['description'] !== null) {
            return __($item['description']);
        }

        $key = 'navigation.desc.'.str_replace('.', '_', $item['route']);
        $text = __($key);

        return $text === $key ? null : $text;
    }

    /**
     * All registered items, sorted, with resolved URLs. Items whose route does
     * not exist are silently skipped. Permission filtering is left to the caller
     * (the shared prop layer), which has the request user in hand.
     *
     * @return array<int, array{label: string, url: string, icon: string, permission: string|null, group: string|null, description: string|null}>
     */
    public function compose(): array
    {
        $valid = array_filter($this->items, fn (array $i) => app('router')->has($i['route']));

        usort($valid, fn (array $a, array $b) => $a['sort'] <=> $b['sort']);

        return array_map(fn (array $i) => [
            'label' => __($i['label']),
            'url' => route($i['route'], absolute: false),
            'icon' => $i['icon'],
            'permission' => $i['permission'],
            'group' => $i['group'],
            'description' => $this->describe($i),
        ], $valid);
    }

    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        return $this->items;
    }
}
