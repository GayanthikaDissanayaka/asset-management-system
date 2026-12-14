<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            ! Schema::hasTable('users')
            || ! Schema::hasColumn('users', 'role_id')
            || ! Schema::hasTable('roles')
            || ! Schema::hasTable('csc_depots')
        ) {
            throw new RuntimeException(
                'Scoped authentication requires the canonical database/ceb_uva_ams.sql schema. '
                . 'Import that schema before running this migration.'
            );
        }

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'scope_level')) {
                $table->string('scope_level', 20)->default('own_records')->after('scope_assigned');
            }
            if (! Schema::hasColumn('users', 'service_centre_id')) {
                $table->string('service_centre_id', 12)->nullable()->after('csc_id');
            }
            if (! Schema::hasColumn('users', 'must_change_password')) {
                $table->boolean('must_change_password')->default(false)->after('password_hash');
            }
            if (! Schema::hasColumn('users', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        if (! Schema::hasTable('role_permissions')) {
            Schema::create('role_permissions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('role_id', 12)->charset('ascii')->collation('ascii_bin');
                $table->string('permission', 80);
                $table->timestamps();

                $table->unique(['role_id', 'permission']);
                $table->foreign('role_id')->references('role_id')->on('roles')->cascadeOnDelete();
            });
        }

        DB::table('users')->whereNull('service_centre_id')->update([
            'service_centre_id' => DB::raw('csc_id'),
        ]);

        DB::table('users')->whereNotNull('csc_id')->update([
            'scope_level' => 'service_centre',
        ]);
        DB::table('users')->whereNull('csc_id')->whereNotNull('area_id')->update([
            'scope_level' => 'area',
        ]);
        DB::table('users')
            ->whereIn('role_id', DB::table('roles')->select('role_id')->where('role_code', 'ADMIN'))
            ->update([
                'scope_level' => 'province',
                'must_change_password' => true,
            ]);

        if (Schema::hasTable('personal_access_tokens')) {
            DB::table('personal_access_tokens')
                ->whereIn('tokenable_id', DB::table('users as u')
                    ->join('roles as r', 'r.role_id', '=', 'u.role_id')
                    ->whereNotIn('r.role_code', ['ADMIN', 'CE', 'EE', 'ES', 'DRAFTSMAN', 'GUEST'])
                    ->select('u.user_id'))
                ->delete();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('role_permissions');

        if (! Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            foreach (['scope_level', 'service_centre_id', 'must_change_password', 'deleted_at'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
