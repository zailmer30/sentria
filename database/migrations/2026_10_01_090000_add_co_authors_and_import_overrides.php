<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->jsonb('co_authors')->nullable()->after('external_author');
        });

        Schema::table('legislation_import_batches', function (Blueprint $table): void {
            $table->jsonb('overrides')->nullable()->after('preview');
        });
    }

    public function down(): void
    {
        Schema::table('legislation_import_batches', function (Blueprint $table): void {
            $table->dropColumn('overrides');
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->dropColumn('co_authors');
        });
    }
};
