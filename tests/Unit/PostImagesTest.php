<?php

namespace coderstape\Press\Tests;

use coderstape\Press\Images\PostImages;
use coderstape\Press\ImaginShortcode;
use coderstape\Press\MarkdownParser;
use PHPUnit\Framework\Attributes\Test;

class PostImagesTest extends TestCase
{
    #[Test]
    public function it_reads_the_cover_from_the_head()
    {
        $this->assertSame('https://x.test/s3/a.jpg', PostImages::cover("---\ntitle: T\nimg: https://x.test/s3/a.jpg\ndate: May 1\n---\nBody"));
        $this->assertNull(PostImages::cover("---\ntitle: T\n---\nimg: https://x.test/s3/a.jpg"));
    }

    #[Test]
    public function an_empty_cover_head_does_not_swallow_the_next_line()
    {
        $this->assertNull(PostImages::cover("---\ntitle: T\nimg: \n---\nBody"));
        $this->assertNull(PostImages::cover("---\ntitle: T\nimg:\ndate: May 1\n---\nBody"));
        $this->assertNull(PostImages::cover("---\ntitle: T\nimg: ---\nBody"));
    }

    #[Test]
    public function a_closing_fence_on_the_same_line_is_not_part_of_the_cover()
    {
        $source = "---\ntitle: T\nimg: https://x.test/s3/a.jpg---\nBody";

        $this->assertSame('https://x.test/s3/a.jpg', PostImages::cover($source));
        $this->assertSame("---\ntitle: T\n---\nBody", PostImages::withoutCover($source));
    }

    #[Test]
    public function removing_the_cover_touches_nothing_else()
    {
        $this->assertSame(
            "---\r\ntitle: T\r\ndate: May 1\r\n---\r\nimg: stays",
            PostImages::withoutCover("---\r\ntitle: T\r\nimg: https://x.test/s3/a.jpg\r\ndate: May 1\r\n---\r\nimg: stays")
        );
    }

    #[Test]
    public function it_reads_tags_with_damaged_addresses()
    {
        $tags = PostImages::tags("---\ntitle: T\n---\n<img src=\" https:/www.x.test/s3/a.jpg\r\n\" alt=\"The Captain's &amp; crew\" class=\"w-full  mb-8\">\n<img class='w-1/2' src='https://x.test/s3/b.png'>");

        $this->assertSame('https://www.x.test/s3/a.jpg', $tags[0]['url']);
        $this->assertSame("The Captain's & crew", $tags[0]['alt']);
        $this->assertSame('w-full mb-8', $tags[0]['class']);
        $this->assertSame(['https://x.test/s3/b.png', '', 'w-1/2'], [$tags[1]['url'], $tags[1]['alt'], $tags[1]['class']]);
    }

    #[Test]
    public function the_same_photo_twice_gets_two_places_and_an_unmoved_tag_stays()
    {
        $html = '<p><img src="/s3/a.jpg"></p><img src="/s3/b.jpg"><img src="/s3/a.jpg">';
        $tags = PostImages::tags($html);

        $this->assertSame(
            '<p>ONE</p><img src="/s3/b.jpg">TWO',
            PostImages::swap($html, $tags, [0 => 'ONE', 2 => 'TWO'])
        );
    }

    #[Test]
    public function it_refuses_text_whose_photos_do_not_line_up()
    {
        $tags = PostImages::tags('<img src="/s3/a.jpg"><img src="/s3/b.jpg">');

        $this->assertNull(PostImages::swap('<img src="/s3/b.jpg"><img src="/s3/a.jpg">', $tags, []));
        $this->assertNull(PostImages::swap('<img src="/s3/a.jpg">', $tags, []));
    }

    #[Test]
    public function the_shortcode_it_writes_is_one_the_blog_expands()
    {
        $code = PostImages::shortcode('blog-9-image-1', 1600, 1200, 'w-full md:w-1/2 mb-8');
        $seen = [];

        foreach ([$code, MarkdownParser::parse($code), '<div class="flex">' . $code . $code . '</div>'] as $html) {
            $out = ImaginShortcode::expand($html, function ($params) use (&$seen) {
                $seen[] = $params;

                return '[ok]';
            });

            $this->assertStringNotContainsString('@imagin', $out);
        }

        $this->assertCount(4, $seen);
        $this->assertSame(['location' => 'blog-9-image-1', 'width' => '1600', 'height' => '1200', 'class' => 'w-full md:w-1/2 mb-8'], $seen[1]);
    }

    #[Test]
    public function a_class_the_shortcode_cannot_carry_is_dropped()
    {
        $this->assertStringNotContainsString('class', PostImages::shortcode('a', 1, 1, "it's"));
    }

    #[Test]
    public function it_finds_the_library_key_in_a_processor_address()
    {
        $payload = base64_encode(json_encode(['bucket' => 'b', 'key' => 'images/imagin/a.jpg', 'edits' => ['resize' => ['width' => 10]]]));

        $this->assertSame('images/imagin/a.jpg', PostImages::libraryKey('https://old.cloudfront.net/' . $payload));
        $this->assertNull(PostImages::libraryKey('https://x.test/s3/a.jpg'));
        $this->assertNull(PostImages::libraryKey(''));
    }

    #[Test]
    public function a_line_break_inside_a_tag_still_lines_up_after_parsing()
    {
        $source = "<img src=\"https://x.test/s3/a.jpg\r\n\" class=\"w-full\">\r\n\r\nText.";

        $this->assertStringContainsString('ONE', PostImages::swap(MarkdownParser::parse($source), PostImages::tags($source), [0 => 'ONE']));
    }
}
