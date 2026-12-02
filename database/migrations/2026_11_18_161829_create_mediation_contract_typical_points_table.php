<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateMediationContractTypicalPointsTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('mediation_contract_typical_points', function (Blueprint $table) {
            $table->increments('point_id');
            // Пункты договора вложенные (раздел → пункт → подпункт)
            $table->integer('parent_id')->unsigned()->nullable();
            $table->foreign('parent_id')->references('point_id')->on('mediation_contract_typical_points')->onDelete('cascade');
            $table->text('content');
            $table->string('content_type')->default('point');
            $table->integer('lang_id')->unsigned()->default(2);
            $table->foreign('lang_id')->references('lang_id')->on('languages');
            $table->integer('show_status_id')->default(1)->unsigned();
            $table->foreign('show_status_id')->references('show_status_id')->on('show_status');
            $table->integer('sort_num')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('mediation_contract_typical_points');
    }
}