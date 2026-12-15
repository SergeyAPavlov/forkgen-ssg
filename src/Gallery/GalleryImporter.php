<?php

declare(strict_types=1);

namespace ForkGen\Gallery;

use ForkGen\Content\FieldNames;
use ForkGen\Exceptions\ForkGenException;

/**
 * Imports pictures into a content tree (docs/spec.md, section 34): scans the sources of the
 * plan, orders the pictures, resolves the field values and writes the files of the chosen
 * layout — frames of a record (layout "frames"), an album with a cover, a date and frames
 * (layout "album") or fields right in the target directory (layout "fields").
 *
 * The import has two phases: everything is validated first (plan, target, names, readable
 * sources, sidecars, EXIF) and only then the files are written, so a broken plan leaves no
 * half-written target. A dry run stops after the validation and prints what would be written.
 *
 * With the same driver a repeated import renders the same bytes; the driver is the only
 * source of image bytes (GD and Imagick encoders differ, the content repository keeps one).
 */
final class GalleryImporter
{
    /** @var array<string, array<string, string>> source file => EXIF tags */
    private array $exif = [];

    public function __construct(private readonly ImageDriver $driver) {}

    /**
     * @throws ForkGenException when the plan cannot be imported
     */
    public function import(Plan $plan, bool $force = false, bool $dryRun = false): ImportReport
    {
        $this->assertTarget($plan, $force);

        ['candidates' => $candidates, 'skipped' => $skipped] = $this->collect($plan);

        if ($candidates === []) {
            throw new ForkGenException(sprintf(
                'No image files found in the sources of plan "%s".',
                $plan->label,
            ));
        }

        $frames = $this->frames($plan, $candidates);
        $files = $this->plannedFiles($plan, $frames);

        if (!$dryRun) {
            $this->write($plan, $files);
        }

        return new ImportReport(
            dryRun: $dryRun,
            driver: $this->driver->name(),
            target: $plan->targetLabel,
            frames: count($frames),
            skipped: $skipped,
            files: array_keys($files),
            routes: RoutesSnippet::for($plan),
        );
    }

    /**
     * Target must be free (an existing directory with entries is refused without --force),
     * and the target is created only by write() after the whole plan is validated.
     */
    private function assertTarget(Plan $plan, bool $force): void
    {
        if (is_file($plan->target)) {
            throw new ForkGenException(sprintf('Target "%s" is a file, not a directory.', $plan->targetLabel));
        }

        if (!is_dir($plan->target)) {
            return;
        }

        $entries = scandir($plan->target);

        if ($entries === false) {
            throw new ForkGenException(sprintf('Cannot read directory "%s".', $plan->targetLabel));
        }

        if (!$force && count(array_diff($entries, ['.', '..'])) > 0) {
            throw new ForkGenException(sprintf('Target directory "%s" is not empty.', $plan->targetLabel));
        }
    }

    /**
     * Image candidates of all sources in the order of the plan; files matching the "skip"
     * regex are reported instead. Hidden files and files that are not pictures are ignored.
     *
     * @return array{candidates: list<array{file: string, name: string}>, skipped: list<string>}
     */
    private function collect(Plan $plan): array
    {
        $candidates = [];
        $skipped = [];

        foreach ($plan->sources as $source) {
            $entries = scandir($source);

            if ($entries === false) {
                throw new ForkGenException(sprintf('Cannot read directory "%s".', $source));
            }

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                    continue;
                }

                $file = $source . DIRECTORY_SEPARATOR . $entry;

                if (!is_file($file) || !ImageFile::isImage($entry)) {
                    continue;
                }

                if ($plan->skip !== null && preg_match($plan->skip, $entry) === 1) {
                    $skipped[] = $entry;

                    continue;
                }

                $candidates[] = ['file' => $file, 'name' => $entry];
            }
        }

        $this->sort($plan, $candidates);
        sort($skipped, SORT_STRING);

        return ['candidates' => $candidates, 'skipped' => $skipped];
    }

    /**
     * @param list<array{file: string, name: string}> $candidates
     */
    private function sort(Plan $plan, array &$candidates): void
    {
        if ($plan->order === 'name') {
            usort($candidates, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name'])
                ?: strcmp($a['file'], $b['file']));

            return;
        }

        if ($plan->order === 'mtime') {
            usort($candidates, static function (array $a, array $b): int {
                $left = @filemtime($a['file']);
                $right = @filemtime($b['file']);

                return ($left === false ? 0 : $left) <=> ($right === false ? 0 : $right)
                    ?: strnatcasecmp($a['name'], $b['name'])
                    ?: strcmp($a['file'], $b['file']);
            });

            return;
        }

        $dates = [];

        foreach ($candidates as $candidate) {
            $tags = $this->exifTags($candidate['file']);
            $date = $tags['DateTimeOriginal'] ?? $tags['DateTime'] ?? null;

            if ($date === null || trim($date) === '') {
                throw new ForkGenException(sprintf(
                    'Image "%s" has no EXIF date to order by.',
                    $candidate['name'],
                ));
            }

            $dates[$candidate['file']] = $date;
        }

        usort($candidates, static fn(array $a, array $b): int => strcmp($dates[$a['file']], $dates[$b['file']])
            ?: strnatcasecmp($a['name'], $b['name'])
            ?: strcmp($a['file'], $b['file']));
    }

    /**
     * Frames of the plan: the number after the sort, the named groups of the "parse" regex
     * and the validation of every source by the driver (a file the driver cannot read fails
     * before anything is written).
     *
     * @param list<array{file: string, name: string}> $candidates
     *
     * @return list<Frame>
     */
    private function frames(Plan $plan, array $candidates): array
    {
        $frames = [];
        $number = 0;

        foreach ($candidates as $candidate) {
            $number++;
            $groups = [];

            if ($plan->parse !== null) {
                $base = pathinfo($candidate['name'], PATHINFO_FILENAME);

                if (preg_match($plan->parse, $base, $matches) !== 1) {
                    throw new ForkGenException(sprintf(
                        'Image "%s" does not match the "parse" regex of plan "%s".',
                        $candidate['name'],
                        $plan->label,
                    ));
                }

                foreach ($matches as $key => $value) {
                    if (is_string($key)) {
                        $groups[$key] = $value;
                    }
                }
            }

            $frame = new Frame($number, $candidate['file'], $candidate['name'], $groups);
            $this->driver->dimensions($frame->file);
            $frames[] = $frame;
        }

        return $frames;
    }

    /**
     * Files the plan will write, keyed by their path relative to the target and sorted: the
     * image, its thumbs, the fields, the description and — for layout "album" — the cover,
     * title.md and date.txt. A name that resolves twice is an output collision.
     *
     * @param list<Frame> $frames
     *
     * @return array<string, array{type: string, source: string, max_width: int|null, max_height: int|null, quality: int, format: string, content: string}>
     */
    private function plannedFiles(Plan $plan, array $frames): array
    {
        $files = [];

        foreach ($frames as $frame) {
            $directory = $plan->layout === 'fields' ? '' : sprintf('frame-%02d', $frame->number);
            $image = $this->fieldName($this->resolveTemplate($plan->imageName, $frame), $plan);
            $extension = ImageFile::extension($frame->file, $plan->imageFormat);

            $this->addFile($files, self::join($directory, $image . '.' . $extension), [
                'type' => 'image',
                'source' => $frame->file,
                'max_width' => $plan->maxWidth,
                'max_height' => $plan->maxHeight,
                'quality' => $plan->quality,
                'format' => $plan->imageFormat,
                'content' => '',
            ], $plan);

            foreach ($plan->thumbs as $thumb) {
                $name = $this->fieldName($this->resolveTemplate($thumb['name'], $frame), $plan);

                $this->addFile($files, self::join($directory, $name . '.' . $extension), [
                    'type' => 'image',
                    'source' => $frame->file,
                    'max_width' => $thumb['size'],
                    'max_height' => $thumb['size'],
                    'quality' => $thumb['quality'],
                    'format' => $plan->imageFormat,
                    'content' => '',
                ], $plan);
            }

            foreach ($this->frameFields($plan, $frame) as $field) {
                $this->addFile($files, self::join($directory, $field['name'] . '.' . $field['extension']), [
                    'type' => 'text',
                    'source' => '',
                    'max_width' => null,
                    'max_height' => null,
                    'quality' => 82,
                    'format' => 'txt',
                    'content' => $field['content'],
                ], $plan);
            }

            $alt = $this->frameAlt($plan, $frame);

            if ($alt !== null) {
                $this->addFile($files, self::join($directory, 'alt.md'), [
                    'type' => 'text',
                    'source' => '',
                    'max_width' => null,
                    'max_height' => null,
                    'quality' => 82,
                    'format' => 'txt',
                    'content' => $alt,
                ], $plan);
            }
        }

        if ($plan->layout === 'album') {
            $this->addAlbumFiles($files, $plan, $frames);
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param array<string, array{type: string, source: string, max_width: int|null, max_height: int|null, quality: int, format: string, content: string}> $files
     * @param array{type: string, source: string, max_width: int|null, max_height: int|null, quality: int, format: string, content: string}             $entry
     */
    private function addFile(array &$files, string $path, array $entry, Plan $plan): void
    {
        if (isset($files[$path])) {
            throw new ForkGenException(sprintf('Output collision: "%s" in plan "%s".', $path, $plan->label));
        }

        $files[$path] = $entry;
    }

    /**
     * Cover, title.md and date.txt of layout "album" (docs/spec.md, section 34): the cover is
     * the frame "album.cover" rendered from its source with "album.cover_resize", the date is
     * the min or max value of the field "date" of the frames.
     *
     * @param array<string, array{type: string, source: string, max_width: int|null, max_height: int|null, quality: int, format: string, content: string}> $files
     * @param list<Frame>                                                                                                                                $frames
     */
    private function addAlbumFiles(array &$files, Plan $plan, array $frames): void
    {
        $number = $plan->albumCover ?? 1;
        $cover = $frames[$number - 1] ?? null;

        if ($cover === null) {
            throw new ForkGenException(sprintf(
                'Album cover frame %d is out of range (1..%d) in plan "%s".',
                $number,
                count($frames),
                $plan->label,
            ));
        }

        $this->addFile($files, 'cover.' . ImageFile::extension($cover->file, $plan->imageFormat), [
            'type' => 'image',
            'source' => $cover->file,
            'max_width' => $plan->coverMaxWidth,
            'max_height' => $plan->coverMaxHeight,
            'quality' => $plan->coverQuality,
            'format' => $plan->imageFormat,
            'content' => '',
        ], $plan);

        $title = $plan->albumTitle ?? basename($plan->target);

        $this->addFile($files, 'title.md', [
            'type' => 'text',
            'source' => '',
            'max_width' => null,
            'max_height' => null,
            'quality' => 82,
            'format' => 'txt',
            'content' => self::withNewline($title),
        ], $plan);

        if ($plan->albumDate === null) {
            return;
        }

        $index = null;

        foreach ($plan->fields as $position => $definition) {
            if ($definition['name'] === 'date') {
                $index = $position;

                break;
            }
        }

        $values = [];

        if ($index !== null) {
            foreach ($frames as $frame) {
                $fields = $this->frameFields($plan, $frame);
                $value = trim($fields[$index]['content'] ?? '');

                if ($value !== '') {
                    $values[] = $value;
                }
            }
        }

        if ($values === []) {
            throw new ForkGenException(sprintf('No "date" values in plan "%s" for "album.date".', $plan->label));
        }

        sort($values, SORT_STRING);
        $date = $plan->albumDate === 'max' ? $values[count($values) - 1] : $values[0];

        $this->addFile($files, 'date.txt', [
            'type' => 'text',
            'source' => '',
            'max_width' => null,
            'max_height' => null,
            'quality' => 82,
            'format' => 'txt',
            'content' => self::withNewline($date),
        ], $plan);
    }

    /**
     * Text fields of a frame: names are templates resolved for the frame, the content is a
     * value with one trailing newline; "format: date" turns the value into "YYYY-MM-DD".
     *
     * @return list<array{name: string, content: string, extension: string}>
     */
    private function frameFields(Plan $plan, Frame $frame): array
    {
        $result = [];

        foreach ($plan->fields as $definition) {
            $name = $this->fieldName($this->resolveTemplate($definition['name'], $frame), $plan);
            [$value, $extension] = $this->fieldValue($plan, $definition, $frame);

            if ($definition['format'] === 'date') {
                try {
                    $value = Exif::date($value);
                } catch (ForkGenException $error) {
                    throw new ForkGenException(sprintf(
                        'Field "%s" in plan "%s": %s',
                        $definition['name'],
                        $plan->label,
                        $error->getMessage(),
                    ));
                }

                $extension = 'txt';
            }

            $result[] = ['name' => $name, 'content' => self::withNewline($value), 'extension' => $extension];
        }

        return $result;
    }

    /**
     * @param array{name: string, from: string, format: string} $definition
     *
     * @return array{string, string} value and file extension
     */
    private function fieldValue(Plan $plan, array $definition, Frame $frame): array
    {
        $from = $definition['from'];

        if (str_starts_with($from, 'exif.')) {
            $tag = substr($from, 5);
            $value = $this->exifTags($frame->file)[$tag] ?? null;

            if ($value === null || $value === '') {
                throw new ForkGenException(sprintf(
                    'Field "%s" of plan "%s": EXIF tag "%s" is missing in "%s".',
                    $definition['name'],
                    $plan->label,
                    $tag,
                    $frame->name,
                ));
            }

            return [$value, 'txt'];
        }

        if (str_starts_with($from, 'name.')) {
            return [$frame->groups[substr($from, 5)] ?? '', 'txt'];
        }

        if ($from === 'sidecar') {
            $sidecar = $this->sidecar($frame->file, false);

            if ($sidecar === null) {
                throw new ForkGenException(sprintf(
                    'Sidecar for "%s" was not found (expected "%s.md" or "%s.txt").',
                    $frame->name,
                    pathinfo($frame->name, PATHINFO_FILENAME),
                    pathinfo($frame->name, PATHINFO_FILENAME),
                ));
            }

            return [$sidecar['content'], $sidecar['extension']];
        }

        return [$this->resolveTemplate($from, $frame), 'txt'];
    }

    /**
     * Description of a frame: "alt: sidecar" takes the sidecar next to the picture when there
     * is one (the description is optional), a literal template is always written.
     */
    private function frameAlt(Plan $plan, Frame $frame): ?string
    {
        if ($plan->alt === null) {
            return null;
        }

        if ($plan->alt === 'sidecar') {
            $sidecar = $this->sidecar($frame->file, true);

            return $sidecar === null ? null : $sidecar['content'];
        }

        return self::withNewline($this->resolveTemplate($plan->alt, $frame));
    }

    /**
     * Sidecar of a picture: "<name>.md" or "<name>.txt" in the directory of the picture;
     * both at once is ambiguous. Text is normalized to UTF-8 without BOM, LF and one trailing
     * newline.
     *
     * @return array{content: string, extension: string}|null null when optional and missing
     */
    private function sidecar(string $file, bool $optional): ?array
    {
        $base = preg_replace('/\.[^.\/\\\\]+$/', '', $file) ?? $file;
        $markdown = $base . '.md';
        $text = $base . '.txt';
        $hasMarkdown = is_file($markdown);
        $hasText = is_file($text);

        if ($hasMarkdown && $hasText) {
            throw new ForkGenException(sprintf(
                'Ambiguous sidecar for "%s": both "%s" and "%s" exist.',
                basename($file),
                basename($markdown),
                basename($text),
            ));
        }

        if (!$hasMarkdown && !$hasText) {
            if ($optional) {
                return null;
            }

            throw new ForkGenException(sprintf(
                'Sidecar for "%s" was not found (expected "%s" or "%s").',
                basename($file),
                basename($markdown),
                basename($text),
            ));
        }

        $path = $hasMarkdown ? $markdown : $text;
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new ForkGenException(sprintf('Cannot read sidecar "%s".', $path));
        }

        return ['content' => self::normalizeText($contents), 'extension' => $hasMarkdown ? 'md' : 'txt'];
    }

    /**
     * EXIF tags of a source file, read once per import.
     *
     * @return array<string, string>
     */
    private function exifTags(string $file): array
    {
        return $this->exif[$file] ??= Exif::read($file);
    }

    /**
     * Name template of the plan with "{n}", "{n:02}" and "{slug}" of the frame substituted.
     */
    private function resolveTemplate(string $template, Frame $frame): string
    {
        $resolved = preg_replace_callback(
            '/\{n(?::(\d+))?\}|\{slug\}/',
            static function (array $matches) use ($frame): string {
                if ($matches[0] === '{slug}') {
                    return $frame->slug();
                }

                $width = isset($matches[1]) ? (int) $matches[1] : 0;

                return $frame->number($width);
            },
            $template,
        );

        return $resolved ?? $template;
    }

    /**
     * A resolved name must be a field name of section 6.1: the template may put the frame
     * number or the slug into it, but a typo or a reserved word is an error of the plan.
     */
    private function fieldName(string $name, Plan $plan): string
    {
        if (!FieldNames::isValid($name) || FieldNames::isReserved($name)) {
            throw new ForkGenException(sprintf(
                'Name "%s" of plan "%s" is not a valid field name.',
                $name,
                $plan->label,
            ));
        }

        return $name;
    }

    /**
     * Writes the planned files into the target: images are rendered by the driver per file
     * (the whole plan was validated before), text files are written as is. Every path is a
     * relative path of validated names, so nothing leaves the target directory.
     *
     * @param array<string, array{type: string, source: string, max_width: int|null, max_height: int|null, quality: int, format: string, content: string}> $files
     */
    private function write(Plan $plan, array $files): void
    {
        foreach ($files as $relative => $entry) {
            $absolute = $plan->target . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $directory = dirname($absolute);

            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new ForkGenException(sprintf('Cannot create directory "%s".', $directory));
            }

            $bytes = $entry['type'] === 'image'
                ? $this->driver->render(
                    $entry['source'],
                    $entry['max_width'],
                    $entry['max_height'],
                    $entry['format'],
                    $entry['quality'],
                    $plan->background,
                )['bytes']
                : $entry['content'];

            if (file_put_contents($absolute, $bytes) === false) {
                throw new ForkGenException(sprintf('Cannot write file "%s".', $absolute));
            }
        }
    }

    private static function join(string $directory, string $name): string
    {
        return $directory === '' ? $name : $directory . '/' . $name;
    }

    /**
     * Text with one trailing newline: "2026-05-01" becomes "2026-05-01\n", an empty value
     * stays empty.
     */
    private static function withNewline(string $value): string
    {
        $trimmed = rtrim($value, "\r\n");

        return $trimmed === '' ? '' : $trimmed . "\n";
    }

    /**
     * UTF-8 without BOM, LF line breaks, one trailing newline.
     */
    private static function normalizeText(string $text): string
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return self::withNewline(rtrim($text));
    }
}
