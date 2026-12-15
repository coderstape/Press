<?php

namespace coderstape\Press\Images;

use GrandeBerg\Imagin\Ai\Enricher;
use GrandeBerg\Imagin\AssetIngest;
use GrandeBerg\Imagin\DamWarmer;
use GrandeBerg\Imagin\ImaginAlbum;
use GrandeBerg\Imagin\ImaginLocation;
use GrandeBerg\Imagin\ImaginUpload;
use GrandeBerg\Imagin\SourceOptimizer;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Imagin, through the same doors an editor's upload uses: AssetIngest
 * (dedupe, oversize shrink, full-size master kept), then Enricher
 * (description and tags) and DamWarmer (library thumbnails).
 */
class ImaginStore implements ImageStore
{
    protected ?ImaginAlbum $album = null;

    /**
     * @param  string|null  $albumSlug  album new photos are filed under
     */
    public function __construct(protected ?string $albumSlug = null)
    {
    }

    public function unavailable(): ?string
    {
        if (! class_exists(AssetIngest::class)) {
            return 'Imagin is not installed.';
        }

        if ($this->albumSlug !== null) {
            // imagin:ingest's rule: a typo must not mint an album.
            $this->album = ImaginAlbum::where('slug', $this->albumSlug)->first();

            if (! $this->album) {
                return "Unknown album '{$this->albumSlug}'.";
            }
        }

        return null;
    }

    public function import(string $url, string $name): array
    {
        if ($key = PostImages::libraryKey($url)) {
            $upload = ImaginUpload::whereIn('image_key', [$key, '/' . $key])->first()
                ?? throw new RuntimeException('no longer in the library');

            return $this->describe($upload, false);
        }

        $path = tempnam(sys_get_temp_dir(), 'press-image-');

        try {
            $response = Http::timeout(120)->retry(2, 1000, throw: false)->sink($path)->get($url);

            if (! $response->successful()) {
                throw new RuntimeException('answered ' . $response->status());
            }

            $file = new File($path);

            // The same refusals as imagin:ingest, and vectors with them:
            // an @imagin location cannot show an SVG.
            if ($file->getMimeType() === 'image/gif' || ImaginUpload::isVectorMime($file->getMimeType())) {
                throw new RuntimeException($file->getMimeType() . ' is not supported');
            }

            if (! app(SourceOptimizer::class)->dimensionsOf($path)) {
                throw new RuntimeException('not a readable image');
            }

            $extension = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION)) ?: 'jpg';

            $upload = app(AssetIngest::class)->ingest($file, $name . '.' . $extension);
        } finally {
            @unlink($path);
        }

        // A photo the library already had stays where somebody filed it.
        if ($this->album && $upload->wasRecentlyCreated) {
            $this->album->uploads()->attach($upload);
            ImaginUpload::flushLibraryCounts();
        }

        return $this->describe($upload, (bool) $upload->wasRecentlyCreated);
    }

    protected function describe(ImaginUpload $upload, bool $new): array
    {
        if (! $upload->width || ! $upload->height) {
            throw new RuntimeException('Imagin has no size recorded for it');
        }

        return [
            'id' => $upload->id,
            'width' => (int) $upload->width,
            'height' => (int) $upload->height,
            'new' => $new,
        ];
    }

    public function lastNumber(int $postId): int
    {
        return (int) ImaginLocation::where('location', 'like', "blog-{$postId}-image-%")
            ->pluck('location')
            ->map(fn ($location) => (int) substr($location, strlen("blog-{$postId}-image-")))
            ->max();
    }

    public function holds(string $location): bool
    {
        return ImaginLocation::where('location', $location)->exists();
    }

    public function assign(string $location, int $id, int $width, int $height): void
    {
        $upload = ImaginUpload::findOrFail($id);

        // The editor's own assign door, AssignImageController: the photo
        // lands on top of whatever the location already held.
        $upload->locations()->firstOrCreate(['location' => $location], [
            'original_name' => $upload->original_name,
            'stack_order' => 0,
        ])->fill(['width' => $width, 'height' => $height])->save();
    }

    public function release(string $location, int $id): void
    {
        ImaginLocation::where('location', $location)->where('imagin_upload_id', $id)->delete();
    }

    public function finish(int $id, string $fallbackAlt): void
    {
        $upload = ImaginUpload::find($id);

        if (! $upload) {
            return;
        }

        app(Enricher::class)->quietly($upload);

        $upload->refresh();

        if ($upload->alt === null && $fallbackAlt !== '') {
            $upload->update(['alt' => mb_substr($fallbackAlt, 0, 190)]);
            $upload->forgetLocationRenderCaches();
        }

        app(DamWarmer::class)->quietly($upload);
    }
}
