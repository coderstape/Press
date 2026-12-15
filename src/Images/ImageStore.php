<?php

namespace coderstape\Press\Images;

/**
 * Where a post's photos go. The seam that keeps Press free of a hard
 * Imagin dependency and lets the command be tested without a network.
 */
interface ImageStore
{
    /**
     * Why this store cannot be used here, or null when it can.
     */
    public function unavailable(): ?string;

    /**
     * Take a photo into the library.
     *
     * @return array{id: int, width: int, height: int, new: bool}
     *
     * @throws \Throwable  when the photo cannot be read or is refused
     */
    public function import(string $url, string $name): array;

    /**
     * Highest N already used by this post's blog-{id}-image-N locations.
     */
    public function lastNumber(int $postId): int;

    /**
     * Whether a location already shows a photo.
     */
    public function holds(string $location): bool;

    /**
     * Point a location at an imported photo.
     */
    public function assign(string $location, int $id, int $width, int $height): void;

    /**
     * Undo assign() for a post that ended up not being written.
     */
    public function release(string $location, int $id): void;

    /**
     * Describe, tag and size a photo. Runs after assign() (the photo's
     * locations are part of what the describer is told) and BEFORE the
     * post is written, so no page is ever rendered, and cached for a
     * week, without the description. Must not throw.
     */
    public function finish(int $id, string $fallbackAlt): void;
}
