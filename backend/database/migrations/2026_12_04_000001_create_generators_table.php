<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('id_sequences')) {
            throw new RuntimeException('The id_sequences table must exist before generators can be installed.');
        }

        $hasSequence = DB::table('id_sequences')->where('table_name', 'generators')->exists();
        if (! $hasSequence && DB::table('id_sequences')->where('id_prefix', 'GEN')->exists()) {
            throw new RuntimeException('The GEN ID prefix is already assigned to another table.');
        }

        if (! Schema::hasTable('generators')) {
            foreach (['asset_types', 'csc_depots', 'network_nodes'] as $requiredTable) {
                if (! Schema::hasTable($requiredTable)) {
                    throw new RuntimeException(
                        "The {$requiredTable} table must exist before generators can be installed."
                    );
                }
            }

            Schema::create('generators', function (Blueprint $table) {
                $table->string('generator_id', 12)->charset('ascii')->collation('ascii_bin');
                $table->string('asset_id', 12)->charset('ascii')->collation('ascii_bin')->nullable();
                $table->string('asset_type_id', 12)->charset('ascii')->collation('ascii_bin');
                $table->string('csc_id', 12)->charset('ascii')->collation('ascii_bin')->nullable();
                $table->string('node_id', 12)->charset('ascii')->collation('ascii_bin')->nullable();
                $table->decimal('quantity', 12, 3)->default(1);
                $table->date('install_date')->nullable();
                $table->enum('condition_status', ['NEW', 'GOOD', 'FAIR', 'POOR', 'FAULTY', 'UNKNOWN'])
                    ->default('UNKNOWN');
                $table->enum('status', ['ACTIVE', 'PLANNED', 'RETIRED'])->default('ACTIVE');
                $table->string('remarks', 500)->nullable();
                $table->string('created_by', 12)->charset('ascii')->collation('ascii_bin')->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->string('updated_by', 12)->charset('ascii')->collation('ascii_bin')->nullable();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

                $table->primary('generator_id');
                $table->index('asset_type_id', 'ix_gen_type');
                $table->index('csc_id', 'ix_gen_csc');
                $table->index('node_id', 'ix_gen_node');
                $table->index('status', 'ix_gen_status');
                $table->foreign('csc_id', 'fk_gen_csc')
                    ->references('csc_id')->on('csc_depots')->onUpdate('cascade');
                $table->foreign('node_id', 'fk_gen_node')
                    ->references('node_id')->on('network_nodes')->onUpdate('cascade');
                $table->foreign('asset_type_id', 'fk_gen_type')
                    ->references('asset_type_id')->on('asset_types')->onUpdate('cascade');
            });
        }

        if (! $hasSequence) {
            DB::table('id_sequences')->insert([
                'table_name' => 'generators',
                'id_column' => 'generator_id',
                'id_prefix' => 'GEN',
                'pad_width' => 4,
                'last_number' => 0,
                'description' => 'Generator',
            ]);
        }
    }

    public function down(): void
    {
        // Keep this operational table and any generator records on rollback.
    }
};
