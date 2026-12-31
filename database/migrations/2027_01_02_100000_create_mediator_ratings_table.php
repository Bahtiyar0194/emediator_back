<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Оценки медиаторов (договор присоединения, пункты 8.6–8.7).
 *
 * Строка появляется, когда соглашение подписали все: по одной на каждого, кто подписывал
 * за сторону (сама сторона, представитель, директор). stars = null — ещё не оценил.
 * Оценить можно один раз; оператор может исключить недобросовестную оценку (excluded_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mediator_ratings', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('agreement_id')->unsigned();
            $table->foreign('agreement_id')->references('agreement_id')->on('agreements')->onDelete('cascade');
            $table->integer('mediator_id')->unsigned()->index();
            $table->foreign('mediator_id')->references('user_id')->on('users')->onDelete('cascade');
            $table->integer('rater_id')->unsigned()->index();
            $table->foreign('rater_id')->references('user_id')->on('users')->onDelete('cascade');
            $table->unsignedTinyInteger('stars')->nullable();
            $table->timestamp('rated_at')->nullable();
            $table->timestamp('excluded_at')->nullable();
            $table->integer('excluded_by')->unsigned()->nullable();
            $table->timestamps();

            $table->unique(['agreement_id', 'rater_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mediator_ratings');
    }
};
