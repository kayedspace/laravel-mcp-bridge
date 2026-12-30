<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Console;

use Illuminate\Config\Repository;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Support\Facades\Date;
use KayedSpace\McpBridge\Console\Concerns\ReadsInput;
use KayedSpace\McpBridge\Models\McpUpload;
use KayedSpace\McpBridge\Support\Duration;
use Throwable;

class PruneUploadsCommand extends Command
{
    use ReadsInput;

    protected $signature = 'mcp-bridge:prune-uploads
        {--older-than= : How long a staged file is kept, such as 24h; defaults to uploads.ttl}';

    protected $description = 'Delete staged files, used or not, and the upload links that ended with none';

    public function handle(FilesystemFactory $filesystem, Repository $config): int
    {
        $seconds = Duration::seconds(
            $this->stringOption('older-than') ?? $config->get('mcp-bridge.uploads.ttl'),
            86400,
        );

        $before = Date::now()->subSeconds($seconds);
        $deleted = 0;
        $kept = [];

        // The file goes with the row. A staging area that keeps bytes nobody
        // can reach any more is just a slow disk leak, and once its row is
        // gone nothing knows the file is there, so a file that stays keeps it.
        foreach (McpUpload::query()->where('created_at', '<', $before)->cursor() as $upload) {
            // A link's file waits from when it arrived.
            if ($upload->received_at?->greaterThanOrEqualTo($before) === true) {
                continue;
            }

            if ($upload->isAwaited()) {
                // Asked again in the query, since its file can arrive now:
                // a link still open is not dropped, nor one that has its file.
                McpUpload::query()->whereKey($upload->id)->whereNull('received_at')->where('expires_at', '<=', Date::now())->delete();

                continue;
            }

            try {
                $problem = $filesystem->disk($upload->disk)->delete($upload->path) ? null : 'the disk did not delete it.';
            } catch (Throwable $exception) {
                $problem = $exception->getMessage();
            }

            if ($problem !== null) {
                $kept[] = "[{$upload->path}] on the [{$upload->disk}] disk: {$problem}";

                continue;
            }

            $upload->delete();
            $deleted++;
        }

        $this->components->info("Deleted {$deleted} staged files older than {$before->diffForHumans()}.");

        if ($kept === []) {
            return self::SUCCESS;
        }

        $this->components->error('Kept '.count($kept).' staged files that could not be deleted, for the next run to try again. The first is '.$kept[0]);

        return self::FAILURE;
    }
}
