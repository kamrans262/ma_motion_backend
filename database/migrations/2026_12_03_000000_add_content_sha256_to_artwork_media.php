<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('artwork_media', function (Blueprint $table): void {
            $table->char('content_sha256', 64)->nullable();
        });

        // Existing uploads must also be deduplicated. Stream files rather than
        // loading entire videos into memory; missing legacy files remain unique.
        DB::table('artwork_media')
            ->select(['id', 'disk', 'path'])
            ->whereNull('content_sha256')
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    $stream = null;

                    try {
                        $stream = Storage::disk($row->disk)->readStream($row->path);
                        if (! is_resource($stream)) {
                            Log::warning('Could not fingerprint legacy artwork media.', ['media_id' => $row->id]);

                            continue;
                        }

                        $context = hash_init('sha256');
                        if (hash_update_stream($context, $stream) === false || ! feof($stream)) {
                            Log::warning('Could not completely read legacy artwork media.', ['media_id' => $row->id]);

                            continue;
                        }
                        $fingerprint = hash_final($context);
                    } catch (\Throwable $exception) {
                        Log::warning('Could not fingerprint legacy artwork media.', ['media_id' => $row->id]);

                        continue;
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }

                    DB::table('artwork_media')->where('id', $row->id)->update([
                        'content_sha256' => $fingerprint,
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('artwork_media', function (Blueprint $table): void {
            $table->dropColumn('content_sha256');
        });
    }
};
