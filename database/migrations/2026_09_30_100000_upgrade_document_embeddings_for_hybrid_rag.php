<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_embeddings', function (Blueprint $table): void {
            $table->text('context_header')->nullable()->after('chunk_text');
            $table->unsignedSmallInteger('chunk_version')->default(1)->after('model')->index();
        });

        DB::statement('ALTER TABLE document_embeddings ADD COLUMN chunk_tsv tsvector');
        DB::statement('CREATE INDEX document_embeddings_chunk_tsv_index ON document_embeddings USING GIN (chunk_tsv)');

        DB::statement(<<<'SQL'
            UPDATE document_embeddings
            SET chunk_tsv =
                setweight(to_tsvector('english', coalesce(context_header, '')), 'A')
                || setweight(to_tsvector('simple', coalesce(context_header, '')), 'A')
                || setweight(to_tsvector('english', coalesce(section_heading, '')), 'B')
                || setweight(to_tsvector('english', coalesce(chunk_text, '')), 'C')
                || setweight(to_tsvector('simple', coalesce(chunk_text, '')), 'C')
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS document_embeddings_chunk_tsv_index');
        DB::statement('ALTER TABLE document_embeddings DROP COLUMN IF EXISTS chunk_tsv');

        Schema::table('document_embeddings', function (Blueprint $table): void {
            $table->dropIndex(['chunk_version']);
            $table->dropColumn(['context_header', 'chunk_version']);
        });
    }
};
