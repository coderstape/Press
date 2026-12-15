<?php

namespace coderstape\Press\Console;

use coderstape\Press\Author;
use coderstape\Press\Blog;
use coderstape\Press\Images\ImageStore;
use coderstape\Press\Images\ImaginStore;
use coderstape\Press\Images\PostImages;
use coderstape\Press\MarkdownParser;
use coderstape\Press\Post;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Moves the photos of older posts into Imagin and points each post at
 * them, leaving it written the way a post is written today: no `img:`
 * head (the template then shows the {post}-post-main-image location) and
 * @imagin(...) where the body had <img>.
 *
 * Dry run by default; --apply is the only thing that writes.
 *
 * WHAT IT WRITES, PER POST: blogs.data (the source) and posts.body +
 * posts.extra (the rendered copy). Deliberately not press:process and
 * not a re-parse: posts.body gets the same tag-for-shortcode swap as the
 * source, so nothing else on a published page can move, even for a post
 * whose stored body predates a parser change.
 *
 * Author portraits are assigned to blog-author-{id}, for a template to
 * show in place of authors.photo; the author rows are not changed.
 *
 * A photo that cannot be taken in costs that photo, not the post: its
 * tag stays as it was and is listed at the end. Re-running picks up only
 * what is left.
 */
class ImagesToImaginCommand extends Command
{
    protected $signature = 'press:images-to-imagin
                            {--apply : Write the changes. Without this the command only reports.}
                            {--id=* : Only these post ids.}
                            {--limit= : Stop after this many posts.}
                            {--album= : Slug of the (existing) album new photos are filed under.}
                            {--backup= : Append every post\'s original text to this file. Required with --apply.}
                            {--restore= : Put back the posts recorded in a --backup file, then stop.}';

    protected $description = 'Move older posts\' photos into Imagin. Dry run unless --apply.';

    /**
     * Widest box declared for a photo: what posts written today declare.
     */
    protected const WIDTH = 3000;

    /**
     * The cover box every blog template uses.
     */
    protected const COVER = [1920, 1080];

    /**
     * A cover that would lose more than this much of itself to that box
     * stays as it is and is listed: those are logos, tall portraits and
     * wide banners, where the trim takes the subject. A 3:2 photo loses
     * 16%, the same as one uploaded for a post written today.
     */
    protected const MOST_TRIMMED = 0.28;

    /**
     * A byline portrait, shown as a small circle.
     */
    protected const PORTRAIT = 96;

    /**
     * Test seam: the store to use instead of Imagin.
     *
     * @var ImageStore|null
     */
    public static $store = null;

    /**
     * Photos already taken in during this run, by address: one portrait
     * can sit in forty posts.
     *
     * @var array<string, array>
     */
    protected array $imported = [];

    protected array $problems = [];

    public function handle(): int
    {
        if (config('press.driver') !== 'database') {
            $this->error('press:images-to-imagin only supports the \'database\' driver.');

            return 1;
        }

        if ($this->option('restore')) {
            return $this->restore($this->option('restore'));
        }

        $store = static::$store ?? new ImaginStore($this->option('album'));
        $apply = (bool) $this->option('apply');

        if ($apply && ! $this->option('backup')) {
            $this->error('--apply needs --backup=<file>, so that --restore can undo it.');

            return 1;
        }

        if ($apply && ($reason = $store->unavailable())) {
            $this->error($reason);

            return 1;
        }

        $started = microtime(true);
        $posts = $photos = $new = 0;

        // Ids first, one post per step: the originals are long texts and
        // a run lasts hours.
        foreach ($this->postIds() as $postId) {
            if ($this->option('limit') !== null && $posts >= (int) $this->option('limit')) {
                break;
            }

            $post = Post::find($postId);
            $blog = $post ? Blog::find($post->identifier) : null;

            if (! $blog) {
                continue;
            }

            $work = $this->work($post, $blog);

            if (! $work) {
                continue;
            }

            if (! $apply) {
                if (! $this->rehearse($post, $blog, $work)) {
                    continue;
                }

                $posts++;
                $photos += count($work);
                $this->line(sprintf('post %d: %d photo(s)  %s', $post->id, count($work), $post->title));

                continue;
            }

            try {
                [$moved, $added] = $this->move($store, $post, $blog, $work);
            } catch (Throwable $e) {
                $this->problem($post->id, 'post not written: ' . $e->getMessage());

                continue;
            }

            $posts += $moved > 0 ? 1 : 0;
            $photos += $moved;
            $new += $added;

            $this->line(sprintf('%s post %d: %d of %d photo(s)  %s', now()->format('H:i:s'), $post->id, $moved, count($work), $post->title));
        }

        if (! $this->option('id')) {
            $this->portraits($store, $apply);
        }

        $this->report($posts, $photos, $new, $apply);

        // The completion sentinel: a log without it is an interrupted run.
        $this->info('Run complete in ' . round(microtime(true) - $started, 1) . 's.');

        return 0;
    }

    protected function postIds()
    {
        return Post::query()
            ->when($this->option('id'), fn ($query, $ids) => $query->whereIn('id', $ids))
            ->orderByDesc('published_at')
            ->pluck('id');
    }

    /**
     * The photos of one post that should move.
     *
     * @return array<int, array{index: int|null, url: string, alt: string, class: string}>  index null = the cover
     */
    protected function work(Post $post, Blog $blog): array
    {
        $work = [];

        if ($cover = PostImages::cover((string) $blog->data)) {
            $work[] = ['index' => null, 'url' => $cover, 'alt' => (string) $post->title, 'class' => ''];
        }

        foreach (PostImages::tags((string) $blog->data) as $index => $tag) {
            $work[] = ['index' => $index] + $tag;
        }

        return array_values(array_filter($work, function ($photo) use ($post) {
            if ($this->isOurs($photo['url'])) {
                return true;
            }

            $this->problem($post->id, 'left alone, not stored by us: ' . ($photo['url'] ?: '(no address)'));

            return false;
        }));
    }

    /**
     * What a dry run can know without fetching anything: whether the
     * post would be skipped, and whether its text would lay out
     * differently the next time somebody edits it.
     */
    protected function rehearse(Post $post, Blog $blog, array $work): bool
    {
        $source = (string) $blog->data;
        $tags = PostImages::tags($source);

        if (PostImages::swap((string) $post->getRawOriginal('body'), $tags, []) === null) {
            $this->problem($post->id, 'would be skipped: its published copy does not match its source');

            return false;
        }

        $shortcodes = [];

        foreach ($work as $photo) {
            if ($photo['index'] !== null) {
                $shortcodes[$photo['index']] = PostImages::shortcode('x', 1, 1, $photo['class']);
            }
        }

        $this->compare($post, $source, PostImages::swap($source, $tags, $shortcodes));

        return true;
    }

    /**
     * The published copy is safe either way (see write()); this is about
     * the next edit, when the source is parsed again.
     */
    protected function compare(Post $post, string $source, string $newSource): void
    {
        if ($this->body($source) !== $this->body($newSource)) {
            $this->problem($post->id, 'note: its text will be laid out slightly differently the next time it is edited');
        }
    }

    /**
     * Only photos from our own storage move. A picture on somebody
     * else's site is theirs, and a YouTube still is already sized.
     */
    protected function isOurs(string $url): bool
    {
        return preg_match('#^https?://[^/]+/s3/.+#i', $url) || PostImages::libraryKey($url) !== null;
    }

    /**
     * @return array{0: int, 1: int}  photos moved, of which new to the library
     */
    protected function move(ImageStore $store, Post $post, Blog $blog, array $work): array
    {
        $source = (string) $blog->data;
        $stored = (string) $post->getRawOriginal('body');
        $tags = PostImages::tags($source);

        // The published copy must carry the same tags in the same order,
        // or there is no telling which shortcode goes where.
        if (PostImages::swap($stored, $tags, []) === null) {
            $this->problem($post->id, 'post skipped: its published copy does not match its source');

            return [0, 0];
        }

        $number = $store->lastNumber($post->id);
        // Whole words only: this is what the library lists and searches.
        $name = Str::slug(Str::limit((string) $post->title, 60, '', true));
        $shortcodes = $placed = [];
        $cover = false;
        $added = 0;

        try {
            foreach ($work as $photo) {
                try {
                    $image = $this->import($store, $photo['url'], $name . '-' . (count($placed) + 1));
                } catch (Throwable $e) {
                    $this->problem($post->id, $photo['url'] . ': ' . $e->getMessage());

                    continue;
                }

                if ($photo['index'] === null && ($lost = $this->trimmed($image)) > static::MOST_TRIMMED) {
                    $this->problem($post->id, sprintf('cover left as it is, the 16:9 trim would cut %d%% of it: %s', round($lost * 100), $photo['url']));

                    // In the library all the same, for somebody to crop.
                    $store->finish($image['id'], $photo['alt']);

                    continue;
                }

                if ($photo['index'] === null) {
                    $location = $post->id . '-post-main-image';
                    [$width, $height] = static::COVER;
                    $cover = true;
                } else {
                    $location = 'blog-' . $post->id . '-image-' . (++$number);
                    [$width, $height] = $this->box($image, $photo['class']);
                    $shortcodes[$photo['index']] = PostImages::shortcode($location, $width, $height, $photo['class']);
                }

                $store->assign($location, $image['id'], $width, $height);
                $placed[] = [$location, $image['id']];

                if ($image['new']) {
                    $added++;
                }

                $store->finish($image['id'], $photo['alt']);
            }

            if (! $placed) {
                return [0, 0];
            }

            $this->write($post, $blog, $source, $stored, $tags, $shortcodes, $cover);
        } catch (Throwable $e) {
            foreach ($placed as [$location, $id]) {
                $store->release($location, $id);
            }

            throw $e;
        }

        return [count($placed), $added];
    }

    /**
     * A portrait file can be 28 MB and is drawn 48 pixels wide on every
     * post its author wrote.
     */
    protected function portraits(ImageStore $store, bool $apply): void
    {
        foreach (Author::whereNotNull('photo')->orderBy('id')->get() as $author) {
            $url = PostImages::url((string) $author->photo);
            $location = 'blog-author-' . $author->id;

            if (! $this->isOurs($url)) {
                continue;
            }

            if (! $apply) {
                $this->line("author {$author->id}: portrait  {$author->name}");

                continue;
            }

            if ($store->holds($location)) {
                continue;
            }

            try {
                $image = $this->import($store, $url, Str::slug($author->name . ' portrait'));
                $store->assign($location, $image['id'], static::PORTRAIT, static::PORTRAIT);
                $store->finish($image['id'], (string) $author->name);
                $this->line("author {$author->id}: portrait moved  {$author->name}");
            } catch (Throwable $e) {
                $this->problems[] = "author {$author->id}: {$url}: {$e->getMessage()}";
            }
        }
    }

    protected function import(ImageStore $store, string $url, string $name): array
    {
        if (isset($this->imported[$url])) {
            return ['new' => false] + $this->imported[$url];
        }

        return $this->imported[$url] = $store->import(str_replace(' ', '%20', $url), $name);
    }

    /**
     * The box a body photo declares: its OWN proportions, because Imagin
     * crops to the box. Posts written today say 3000x2000 for photos
     * chosen to be that shape; saying it here would cut the top and
     * bottom off every tall one.
     *
     * @return array{0: int, 1: int}
     */
    protected function box(array $image, string $class): array
    {
        if (str_contains($class, 'rounded-full')) {
            return [static::PORTRAIT, static::PORTRAIT];
        }

        $width = min(static::WIDTH, $image['width']);

        return [$width, max(1, (int) round($width * $image['height'] / $image['width']))];
    }

    /**
     * The share of a photo the cover box cuts off.
     */
    protected function trimmed(array $image): float
    {
        $shape = ($image['width'] / $image['height']) / (static::COVER[0] / static::COVER[1]);

        return 1 - min($shape, 1 / $shape);
    }

    protected function write(Post $post, Blog $blog, string $source, string $stored, array $tags, array $shortcodes, bool $cover): void
    {
        $newSource = PostImages::swap($source, $tags, $shortcodes);
        $newStored = PostImages::swap($stored, $tags, $shortcodes);
        $extra = json_decode((string) $post->getRawOriginal('extra'), true) ?: [];

        if ($cover) {
            $newSource = PostImages::withoutCover($newSource);
            unset($extra['img']);
        }

        $this->compare($post, $source, $newSource);

        DB::transaction(function () use ($post, $blog, $source, $stored, $newSource, $newStored, $extra) {
            $now = Blog::whereKey($blog->id)->lockForUpdate()->value('data');

            if ((string) $now !== $source) {
                throw new \RuntimeException('somebody edited it during the run; run again');
            }

            $this->backup($post, $blog, $source, $stored);

            Blog::whereKey($blog->id)->toBase()->update(['data' => $newSource]);
            Post::whereKey($post->id)->toBase()->update([
                'body' => $newStored,
                'extra' => json_encode($extra),
            ]);
        });
    }

    /**
     * What the next ingest would make of a source, photos aside.
     */
    protected function body(string $source): string
    {
        preg_match('/^\-{3}(.*?)\-{3}(.*)/s', $source, $parts);

        return PostImages::skeleton(MarkdownParser::parse(trim($parts[2] ?? $source)));
    }

    protected function backup(Post $post, Blog $blog, string $source, string $stored): void
    {
        $line = json_encode([
            'at' => now()->toIso8601String(),
            'blog_id' => $blog->id,
            'post_id' => $post->id,
            'data' => $source,
            'body' => $stored,
            'extra' => $post->getRawOriginal('extra'),
        ], JSON_THROW_ON_ERROR);

        if (file_put_contents($this->option('backup'), $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('the backup could not be written');
        }
    }

    /**
     * The FIRST record of a post wins: it is the oldest text, and a
     * re-run appends to the same file. The photos stay in the library.
     */
    protected function restore(string $path): int
    {
        if (! is_file($path)) {
            $this->error("No backup at '{$path}'.");

            return 1;
        }

        $done = [];

        foreach (new \SplFileObject($path) as $line) {
            if (trim((string) $line) === '') {
                continue;
            }

            $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

            if (isset($done[$record['post_id']])) {
                continue;
            }

            if ($this->option('id') && ! in_array((string) $record['post_id'], $this->option('id'), true)) {
                continue;
            }

            DB::transaction(function () use ($record) {
                Blog::whereKey($record['blog_id'])->toBase()->update(['data' => $record['data']]);
                Post::whereKey($record['post_id'])->toBase()->update(['body' => $record['body'], 'extra' => $record['extra']]);
            });

            $done[$record['post_id']] = true;
        }

        $this->info('Restored ' . count($done) . ' post(s).');

        return 0;
    }

    protected function problem(int $postId, string $message): void
    {
        $this->problems[] = "post {$postId}: {$message}";
    }

    protected function report(int $posts, int $photos, int $new, bool $apply): void
    {
        if ($this->problems) {
            $this->newLine();
            $this->warn(count($this->problems) . ' thing(s) to look at:');

            foreach ($this->problems as $problem) {
                $this->line('  ' . $problem);
            }
        }

        $this->newLine();
        $this->info($apply
            ? "Moved {$photos} photo(s) in {$posts} post(s); {$new} were new to the library."
            : "Would move {$photos} photo(s) in {$posts} post(s). Nothing was written; re-run with --apply.");
    }
}
