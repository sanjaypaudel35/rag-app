<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('rag_project_settings', function (Blueprint $table) {
            $table->timestamp('vector_store_locked_at')->nullable()->after('vector_store_custom_name')->comment('When the vector store was confirmed by the user and locked from further changes');
        });

        // Projects that already have documents have vectors stored in their current store, so lock them.
        DB::table('rag_project_settings')
            ->whereIn('project_id', DB::table('rag_documents')->select('project_id'))
            ->update(['vector_store_locked_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('rag_project_settings', function (Blueprint $table) {
            $table->dropColumn('vector_store_locked_at');
        });
    }
};
