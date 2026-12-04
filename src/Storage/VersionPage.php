<?php

declare(strict_types=1);

namespace ArtisanToolbox\Core\Storage;

/** @internal */
final readonly class VersionPage
{
    /**
     * @param  list<ObjectVersion>  $versions
     * @param  list<string>  $folders
     */
    public function __construct(
        public array $versions,
        public array $folders,
        public ?VersionCursor $next,
    ) {}

    public function lastKey(): ?string
    {
        $version = $this->versions === [] ? null : $this->versions[array_key_last($this->versions)];
        $folder = $this->folders === [] ? null : $this->folders[array_key_last($this->folders)];

        if ($version === null || ($folder !== null && strcmp($folder, $version->key) > 0)) {
            return $folder;
        }

        return $version->key;
    }
}
