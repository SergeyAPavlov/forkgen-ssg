<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

/**
 * The routes.yaml snippet a gallery import prints (docs/spec.md, section 34): the blocks of
 * the recipe the layout writes, so the user does not have to copy them from the guide.
 *
 * The route path is derived from the target directory: the path inside the nearest
 * "content" directory of the target, otherwise the name of the target itself.
 */
final class RoutesSnippet
{
    /**
     * @return list<string>
     */
    public static function for(Plan $plan): array
    {
        return match ($plan->layout) {
            'album' => self::album($plan),
            'fields' => [
                '# The files are fields of the target page: print them from its template, e.g. {{ cover }}.',
            ],
            default => self::frames($plan),
        };
    }

    /**
     * @return list<string>
     */
    private static function frames(Plan $plan): array
    {
        return [
            '# Add to the route of the record:',
            '- name: photos',
            '  path: "[]"',
            '  repeat: all',
            '  sort: dir.name',
            '  template: photo-item',
            '  wrap: photo-list',
            '  empty: photo-list-empty',
            '  separator: "\n"',
        ];
    }

    /**
     * @return list<string>
     */
    private static function album(Plan $plan): array
    {
        $relative = self::contentRelative($plan->target);
        $parent = dirname($relative);
        $base = $parent === '.' || $parent === '' ? '' : '/' . $parent;
        $teaser = $base === '' ? '/' : $base . '[]';

        return [
            'blocks:',
            '  gallery-teaser:',
            '    path: "' . $teaser . '"',
            '    repeat: range[1:3]',
            '    where: { field: cover }',
            '    sort: date',
            '    order: desc',
            '    template: album-card',
            '    wrap: album-list',
            '    separator: "\n"',
            '',
            'routes:',
            '  - path: ' . ($base === '' ? '/' : $base),
            '    blocks:',
            '      - { name: body, template: gallery }',
            '      - name: albums',
            '        path: "[]"',
            '        repeat: all',
            '        where: { field: cover }',
            '        sort: date',
            '        order: desc',
            '        template: album-card',
            '        wrap: album-list',
            '        empty: album-list-empty',
            '        separator: "\n"',
            '',
            '  - path: ' . ($base === '' ? '/*' : $base . '/*'),
            '    blocks:',
            '      - { name: album, template: album-page }',
            '      - name: photos',
            '        path: "[]"',
            '        repeat: all',
            '        sort: dir.name',
            '        template: photo-item',
            '        wrap: photo-list',
            '        empty: photo-list-empty',
            '        separator: "\n"',
        ];
    }

    /**
     * Target path relative to the nearest "content" directory that contains it, with "/";
     * the base name of the target when the target is not inside a "content" directory.
     */
    private static function contentRelative(string $target): string
    {
        $normalized = str_replace('\\', '/', $target);
        $marker = '/content/';
        $position = strrpos($normalized, $marker);

        if ($position !== false) {
            return substr($normalized, $position + strlen($marker));
        }

        return basename($normalized);
    }
}
