<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consolidations', function (Blueprint $table) {
            if (! Schema::hasColumn('consolidations', 'kind')) {
                $table->string('kind', 20)->default('SACK')->after('service_type');
            }
            if (! Schema::hasColumn('consolidations', 'parent_id')) {
                $table->foreignId('parent_id')->nullable()->after('kind')->constrained('consolidations')->nullOnDelete();
            }
            if (! Schema::hasColumn('consolidations', 'is_receiving')) {
                $table->boolean('is_receiving')->default(false)->after('parent_id');
            }
        });

        DB::table('consolidations')->where('service_type', 'SEA')->update(['kind' => 'CONTAINER']);
        DB::table('consolidations')->where('service_type', '!=', 'SEA')->update(['kind' => 'SACK']);

        Schema::table('preregistrations', function (Blueprint $table) {
            if (! Schema::hasColumn('preregistrations', 'receive_type')) {
                $table->string('receive_type', 20)->nullable()->after('intake_type');
            }
        });
    }

    public function down(): void
    {
        Schema::table('preregistrations', function (Blueprint $table) {
            if (Schema::hasColumn('preregistrations', 'receive_type')) {
                $table->dropColumn('receive_type');
            }
        });

        Schema::table('consolidations', function (Blueprint $table) {
            if (Schema::hasColumn('consolidations', 'parent_id')) {
                $table->dropConstrainedForeignId('parent_id');
            }
            foreach (['kind', 'is_receiving'] as $column) {
                if (Schema::hasColumn('consolidations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
