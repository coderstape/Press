<?php

namespace coderstape\Press\Tests;

use coderstape\Press\Author;
use coderstape\Press\Blog;
use coderstape\Press\Console\ImagesToImaginCommand;
use coderstape\Press\Images\ImageStore;
use coderstape\Press\MarkdownParser;
use coderstape\Press\Post;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class ImagesToImaginCommandTest extends TestCase
{
    use RefreshDatabase;

    protected $store;

    protected string $backup;

    protected function setUp(): void
    {
        parent::setUp();

        config(['press.driver' => 'database', 'press.database' => ['table' => 'blogs']]);

        $this->backup = tempnam(sys_get_temp_dir(), 'press-backup-');

        ImagesToImaginCommand::$store = $this->store = new class implements ImageStore {
            public array $imports = [];
            public array $places = [];
            public array $finished = [];
            public array $sizes = [];
            public int $last = 0;
            public $onFinish = null;

            public function unavailable(): ?string
            {
                return null;
            }

            public function import(string $url, string $name): array
            {
                if (str_contains($url, 'missing')) {
                    throw new RuntimeException('answered 404');
                }

                $this->imports[$url] = $name;
                [$width, $height] = $this->sizes[$url] ?? [4000, 3000];

                return ['id' => count($this->imports), 'width' => $width, 'height' => $height, 'new' => true];
            }

            public function lastNumber(int $postId): int
            {
                return $this->last;
            }

            public function holds(string $location): bool
            {
                return isset($this->places[$location]);
            }

            public function assign(string $location, int $id, int $width, int $height): void
            {
                $this->places[$location] = [$id, $width, $height];
            }

            public function release(string $location, int $id): void
            {
                unset($this->places[$location]);
            }

            public function finish(int $id, string $fallbackAlt): void
            {
                $this->finished[$id] = $fallbackAlt;

                if ($this->onFinish) {
                    ($this->onFinish)();
                }
            }
        };
    }

    protected function tearDown(): void
    {
        ImagesToImaginCommand::$store = null;
        @unlink($this->backup);

        parent::tearDown();
    }

    /**
     * A post the way ingest stores one: the blog id and the post id are
     * made to differ, as they do on both sites.
     */
    protected function blogPost(string $body, ?string $img = null, array $extra = []): Post
    {
        $blog = Blog::factory()->create([
            'data' => "---\ntitle: A Day Out\n" . ($img ? "img: {$img}\n" : '') . "date: May 1\n---\n{$body}",
        ]);

        return Post::factory()->create([
            'id' => $blog->id + 100,
            'identifier' => $blog->id,
            'title' => 'A Day Out',
            'body' => MarkdownParser::parse($body),
            'extra' => json_encode(($img ? ['img' => $img] : []) + ['description' => 'D'] + $extra),
        ]);
    }

    protected function apply(array $options = [])
    {
        return $this->artisan('press:images-to-imagin', $options + ['--apply' => true, '--backup' => $this->backup]);
    }

    #[Test]
    public function a_dry_run_writes_nothing()
    {
        $post = $this->blogPost('<img src="https://x.test/s3/a.jpg">', 'https://x.test/s3/c.jpg');
        $before = [Blog::first()->data, $post->getRawOriginal('body'), $post->extra];

        $this->artisan('press:images-to-imagin')->expectsOutputToContain('Would move 2 photo(s) in 1 post(s)')->assertExitCode(0);

        $post->refresh();
        $this->assertSame($before, [Blog::first()->data, $post->getRawOriginal('body'), $post->extra]);
        $this->assertSame([], $this->store->imports);
    }

    #[Test]
    public function applying_needs_a_backup_file()
    {
        $this->blogPost('<img src="https://x.test/s3/a.jpg">');

        $this->artisan('press:images-to-imagin', ['--apply' => true])->assertExitCode(1);

        $this->assertSame([], $this->store->imports);
    }

    #[Test]
    public function a_post_ends_up_written_the_way_one_is_today()
    {
        $post = $this->blogPost("Intro.\n\n<img src=\"https://x.test/s3/a.jpg\" alt=\"Old words\" class=\"w-full mb-8\">\n\n**Bold** end.", 'https://x.test/s3/c.jpg');

        $this->apply()->expectsOutputToContain('Moved 2 photo(s) in 1 post(s)')->assertExitCode(0);

        $code = "@imagin('location' => 'blog-{$post->id}-image-1', 'width' => '3000', 'height' => '2250', 'class' => 'w-full mb-8')";

        $this->assertSame("---\ntitle: A Day Out\ndate: May 1\n---\nIntro.\n\n{$code}\n\n**Bold** end.", Blog::first()->data);

        $post->refresh();
        $this->assertStringContainsString($code, $post->getRawOriginal('body'));
        $this->assertStringContainsString('<strong>Bold</strong>', $post->getRawOriginal('body'));
        $this->assertSame(['description' => 'D'], json_decode($post->extra, true));

        // The cover location the templates read carries the POST id.
        $this->assertSame([1, 1920, 1080], $this->store->places["{$post->id}-post-main-image"]);
        $this->assertSame([1 => 'A Day Out', 2 => 'Old words'], $this->store->finished);
    }

    #[Test]
    public function a_photo_keeps_its_own_shape()
    {
        $this->store->sizes = ['https://x.test/s3/tall.jpg' => [900, 1600], 'https://x.test/s3/me.jpg' => [5000, 4000]];
        $post = $this->blogPost('<img src="https://x.test/s3/tall.jpg"> <img src="https://x.test/s3/me.jpg" class="w-12 h-12 rounded-full cover">');

        $this->apply();

        $this->assertSame([1, 900, 1600], $this->store->places["blog-{$post->id}-image-1"]);
        $this->assertSame([2, 96, 96], $this->store->places["blog-{$post->id}-image-2"]);
    }

    #[Test]
    public function a_cover_the_trim_would_ruin_stays_and_is_listed()
    {
        $this->store->sizes = ['https://x.test/s3/logo.jpg' => [1200, 1200], 'https://x.test/s3/photo.jpg' => [3000, 2000]];
        $logo = $this->blogPost('<img src="https://x.test/s3/a.jpg">', 'https://x.test/s3/logo.jpg');
        $photo = $this->blogPost('Text.', 'https://x.test/s3/photo.jpg');

        $this->apply()->expectsOutputToContain('would cut 44% of it');

        $this->assertSame('https://x.test/s3/logo.jpg', $logo->fresh()->extra('img'));
        $this->assertArrayNotHasKey("{$logo->id}-post-main-image", $this->store->places);
        $this->assertArrayHasKey("blog-{$logo->id}-image-1", $this->store->places);
        $this->assertNull($photo->fresh()->extra('img'));
    }

    #[Test]
    public function a_photo_that_fails_stays_as_it_was_and_the_rest_move()
    {
        $post = $this->blogPost("<img src=\"https://x.test/s3/missing.jpg\">\n\n<img src=\"https://x.test/s3/b.jpg\">", 'https://x.test/s3/missing-cover.jpg');

        $this->apply()->expectsOutputToContain('missing.jpg: answered 404')->assertExitCode(0);

        $data = Blog::first()->data;
        $this->assertStringContainsString('<img src="https://x.test/s3/missing.jpg">', $data);
        $this->assertStringContainsString("blog-{$post->id}-image-1", $data);
        $this->assertStringContainsString('img: https://x.test/s3/missing-cover.jpg', $data);
        $this->assertSame('https://x.test/s3/missing-cover.jpg', $post->fresh()->extra('img'));
    }

    #[Test]
    public function numbering_continues_after_photos_already_placed()
    {
        $this->store->last = 4;
        $post = $this->blogPost("@imagin('location' => 'blog-1-image-4', 'width' => '1', 'height' => '1')\n\n<img src=\"https://x.test/s3/b.jpg\">");

        $this->apply();

        $this->assertArrayHasKey("blog-{$post->id}-image-5", $this->store->places);
    }

    #[Test]
    public function photos_we_do_not_store_are_left_alone()
    {
        $this->blogPost('<img src="https://img.youtube.com/vi/abc/0.jpg">');
        $before = Blog::first()->data;

        $this->apply()->expectsOutputToContain('not stored by us');

        $this->assertSame($before, Blog::first()->data);
    }

    #[Test]
    public function a_post_edited_during_the_run_is_not_overwritten()
    {
        $post = $this->blogPost('<img src="https://x.test/s3/a.jpg">');
        $this->store->onFinish = fn () => Blog::query()->toBase()->update(['data' => 'EDITED']);

        $this->apply()->expectsOutputToContain('somebody edited it');

        $this->assertSame('EDITED', Blog::first()->data);
        $this->assertStringContainsString('<img', $post->fresh()->getRawOriginal('body'));
        $this->assertSame([], $this->store->places);
    }

    #[Test]
    public function a_published_copy_that_does_not_match_its_source_is_skipped()
    {
        $post = $this->blogPost('<img src="https://x.test/s3/a.jpg">');
        Post::query()->toBase()->update(['body' => '<p>Something else</p>']);

        $this->apply()->expectsOutputToContain('does not match its source');

        $this->assertStringContainsString('<img', Blog::first()->data);
        $this->assertSame([], $this->store->imports);
    }

    #[Test]
    public function running_twice_changes_nothing_more()
    {
        $this->blogPost('<img src="https://x.test/s3/a.jpg">', 'https://x.test/s3/c.jpg');
        $this->apply();
        $after = Blog::first()->data;

        $this->apply()->expectsOutputToContain('Moved 0 photo(s) in 0 post(s)');

        $this->assertSame($after, Blog::first()->data);
        $this->assertCount(1, file($this->backup));
    }

    #[Test]
    public function restore_puts_every_word_back()
    {
        $post = $this->blogPost("<img src=\"https://x.test/s3/a.jpg\">\n\nText with \"quotes\" & ünïcode.", 'https://x.test/s3/c.jpg');
        $before = [Blog::first()->data, $post->getRawOriginal('body'), $post->extra];
        $this->apply();
        $this->assertNotSame($before[0], Blog::first()->data);

        $this->artisan('press:images-to-imagin', ['--restore' => $this->backup])->expectsOutputToContain('Restored 1 post(s)')->assertExitCode(0);

        $post->refresh();
        $this->assertSame($before, [Blog::first()->data, $post->getRawOriginal('body'), $post->extra]);
    }

    #[Test]
    public function portraits_are_placed_once_and_the_author_is_not_changed()
    {
        $author = Author::create(['name' => 'Pat Lee', 'photo' => 'https://x.test/s3/pat.png']);

        $this->apply();
        $this->apply();

        $this->assertSame([1, 96, 96], $this->store->places["blog-author-{$author->id}"]);
        $this->assertCount(1, $this->store->imports);
        $this->assertSame('https://x.test/s3/pat.png', $author->fresh()->photo);
    }
}
