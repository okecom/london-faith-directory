
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->boolean('is_system')->default(false);
            $table->string('system_key')->nullable();
            $table->string('group_type')->default('general');
            $table->string('visibility')->default('public');
            $table->string('status')->default('active');

            $table->unique(
                ['organization_id', 'system_key'],
                'groups_organization_system_key_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->dropUnique('groups_organization_system_key_unique');

            $table->dropColumn([
                'is_system',
                'system_key',
                'group_type',
                'visibility',
                'status',
            ]);
        });
    }
};
