<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flex_image_annotation_layers', function (Blueprint $table): void {
            $table->id();
            $table->char('target_key', 64);
            $table->char('layer_key', 64);
            $table->unsignedInteger('revision');
            $table->json('shapes');
            $table->unique(['target_key', 'layer_key'], 'flex_annotation_target_layer');
        });

        Schema::create('flex_image_annotation_operations', function (Blueprint $table): void {
            $table->unsignedBigInteger('layer_id');
            $table->char('operation_key', 64);
            $table->char('payload_hash', 64);
            $table->unsignedInteger('revision');
            $table->primary(['layer_id', 'operation_key'], 'flex_annotation_operation');
            $table->foreign('layer_id', 'flex_annotation_operation_layer')
                ->references('id')->on('flex_image_annotation_layers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flex_image_annotation_operations');
        Schema::dropIfExists('flex_image_annotation_layers');
    }
};
