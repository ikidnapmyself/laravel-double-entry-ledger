<?php

namespace Ikidnapmyself\DoubleEntryLedger\Anchors;

use Ikidnapmyself\DoubleEntryLedger\Exceptions\AnchorFailed;
use Ikidnapmyself\DoubleEntryLedger\Signing\SignedHead;
use Illuminate\Contracts\Filesystem\Filesystem;

/**
 * One JSON file per period on a filesystem disk. It never overwrites a file.
 */
final class DiskAnchor implements Anchor
{
    public function __construct(private Filesystem $disk, private string $path) {}

    public function anchor(SignedHead $head): string
    {
        $file = trim($this->path, '/')."/{$head->startsOn}_{$head->periodId}.json";
        $contents = json_encode($head->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

        if ($this->disk->exists($file)) {
            if ($this->disk->get($file) !== $contents) {
                throw new AnchorFailed("{$file} already holds a different head.");
            }

            return $file;
        }

        if (! $this->disk->put($file, $contents)) {
            throw new AnchorFailed("Couldn't write {$file}.");
        }

        return $file;
    }
}
