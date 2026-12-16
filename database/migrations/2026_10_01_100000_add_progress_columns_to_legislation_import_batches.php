<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legislation_import_batches', function (Blueprint $table): void {
            $table->foreignUlid('committed_by')
                ->nullable()
                ->after('uploaded_by')
                ->constrained('users')
                ->nullOnDelete();
            $table->unsignedInteger('total_count')->default(0)->after('result');
            $table->unsignedInteger('processed_count')->default(0)->after('total_count');
            $table->unsignedInteger('created_count')->default(0)->after('processed_count');
            $table->unsignedInteger('failed_count')->default(0)->after('created_count');
            $table->text('error_message')->nullable()->after('failed_count');
            $table->timestampTz('started_at')->nullable()->after('committed_at');
            $table->timestampTz('finished_at')->nullable()->after('started_at');
        });
    }

    public function down(): void
    {
        Schema::table('legislation_import_batches', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('committed_by');
            $table->dropColumn([
                'total_count',
                'processed_count',
                'created_count',
                'failed_count',
                'error_message',
                'started_at',
                'finished_at',
            ]);
        });
    }
};
