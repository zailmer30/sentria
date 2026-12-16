<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chamber_media', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->string('media_kind', 20)->default('file');
            $table->string('disk', 40)->default('local');
            $table->string('storage_path', 500);
            $table->string('preview_pdf_path', 500)->nullable();
            $table->string('preview_status', 20)->default('ready');
            $table->string('original_filename', 255);
            $table->string('mime_type', 150);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('auto_attach_category', 40)->nullable();
            $table->unsignedInteger('default_position')->default(0);
            $table->foreignUlid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['auto_attach_category', 'default_position']);
        });

        Schema::create('agenda_item_attachments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('agenda_item_id')->constrained('agenda_items')->cascadeOnDelete();
            $table->foreignUlid('chamber_media_id')->nullable()->constrained('chamber_media')->nullOnDelete();
            $table->string('title', 255);
            $table->unsignedInteger('position')->default(1);
            $table->string('media_kind', 20)->default('file');
            $table->string('disk', 40)->nullable();
            $table->string('storage_path', 500)->nullable();
            $table->string('preview_pdf_path', 500)->nullable();
            $table->string('preview_status', 20)->default('ready');
            $table->string('original_filename', 255);
            $table->string('mime_type', 150);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->foreignUlid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['agenda_item_id', 'position']);
        });

        Schema::table('sessions', function (Blueprint $table) {
            $table->foreignUlid('hall_display_attachment_id')
                ->nullable()
                ->after('hall_display_agenda_item_id')
                ->constrained('agenda_item_attachments')
                ->nullOnDelete();
            $table->json('hall_display_media_state')
                ->nullable()
                ->after('hall_display_view');
        });
    }

    public function down(): void
    {
        Schema::table('sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('hall_display_attachment_id');
            $table->dropColumn('hall_display_media_state');
        });

        Schema::dropIfExists('agenda_item_attachments');
        Schema::dropIfExists('chamber_media');
    }
};
