
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            if (! Schema::hasColumn('groups', 'is_system')) {
                $table->boolean('is_system')->default(false);
            }

            if (! Schema::hasColumn('groups', 'system_key')) {
                $table->string('system_key')->nullable();
            }

            if (! Schema::hasColumn('groups', 'group_type')) {
                $table->string('group_type')->default('general');
            }

            if (! Schema::hasColumn('groups', 'visibility')) {
                $table->string('visibility')->default('public');
            }

            if (! Schema::hasColumn('groups', 'status')) {
                $table->string('status')->default('active');
            }
        });
    }

    public function down(): void
    {
        // Existing database repair: intentionally non-destructive.
    }
};
