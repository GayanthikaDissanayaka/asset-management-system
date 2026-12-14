<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('line_patrol_asset_positions', function (Blueprint $table) {
            $table->id();
            $table->string('segment_key', 40);
            $table->string('asset_source', 20)->charset('ascii')->collation('ascii_bin');
            $table->string('asset_source_id', 12)->charset('ascii')->collation('ascii_bin');
            $table->unsignedBigInteger('map_image_id');
            $table->unsignedInteger('page_no')->default(1);
            $table->decimal('x_pct', 7, 4);
            $table->decimal('y_pct', 7, 4);
            $table->string('marked_by', 12)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->timestamps();

            $table->unique(['segment_key', 'asset_source', 'asset_source_id'], 'line_patrol_asset_position_unique');
            $table->index(['map_image_id', 'page_no']);
            $table->foreign('map_image_id')
                ->references('map_image_id')
                ->on('segment_map_images')
                ->cascadeOnDelete();
            $table->foreign('marked_by')
                ->references('user_id')
                ->on('users')
                ->nullOnDelete()
                ->cascadeOnUpdate();
        });

        Schema::create('line_patrol_records', function (Blueprint $table) {
            $table->id();
            $table->string('segment_key', 40);
            $table->string('asset_source', 20)->charset('ascii')->collation('ascii_bin');
            $table->string('asset_source_id', 12)->charset('ascii')->collation('ascii_bin');
            $table->string('condition_status', 20);
            $table->date('patrol_date');
            $table->text('remarks')->nullable();
            $table->string('performed_by', 12)->charset('ascii')->collation('ascii_bin');
            $table->dateTime('performed_at');

            $table->index(['segment_key', 'performed_at']);
            $table->index(['asset_source', 'asset_source_id', 'performed_at'], 'line_patrol_asset_history_index');
            $table->foreign('performed_by')
                ->references('user_id')
                ->on('users')
                ->cascadeOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('line_patrol_records');
        Schema::dropIfExists('line_patrol_asset_positions');
    }
};
