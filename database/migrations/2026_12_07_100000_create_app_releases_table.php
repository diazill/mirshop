<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rilis aplikasi HP (MIR Kasir) dari GitHub Releases. File APK tidak disimpan di sini: unduhan memakai link aset GitHub.
 * version_major/minor/patch untuk urutan "terbaru" per angka (1.10.0 > 1.9.0), bukan per huruf.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_releases', function (Blueprint $table) {
            $table->id();
            $table->string('app', 30);
            $table->string('version', 30);
            $table->unsignedInteger('version_major');
            $table->unsignedInteger('version_minor');
            $table->unsignedInteger('version_patch');
            $table->string('tag', 40);
            $table->text('notes')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->string('release_url', 500)->nullable();
            $table->string('arm64_url', 500)->nullable();
            $table->unsignedBigInteger('arm64_size')->nullable();
            $table->string('legacy_url', 500)->nullable();
            $table->unsignedBigInteger('legacy_size')->nullable();
            $table->boolean('is_hidden')->default(false);
            $table->timestamps();

            $table->unique(['app', 'version']);
            $table->index(['app', 'version_major', 'version_minor', 'version_patch'], 'app_releases_order_index');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE app_releases ENABLE ROW LEVEL SECURITY');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_releases');
    }
};
