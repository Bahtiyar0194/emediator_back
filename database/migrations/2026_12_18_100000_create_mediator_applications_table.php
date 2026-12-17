<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Заявки медиаторов: стать медиатором или изменить свои данные (объединение, сертификат…).
 *
 * pending  — ждёт проверки администратором; править нельзя, можно отозвать (строка удаляется);
 * returned — администратор вернул на доработку (comment), медиатор исправляет и отправляет снова;
 * approved — данные перенесены в mediators (новому медиатору выдана роль);
 * rejected — отказ (comment), можно подать новую заявку.
 *
 * data — анкета зашифрованным JSON (контакты, объединение, сертификат, о себе).
 * Скан сертификата — отдельным зашифрованным файлом (App\Support\CertificateFiles).
 *
 * В mediators добавляются сведения анкеты, которых раньше не было, — для каталога медиаторов.
 */
class CreateMediatorApplicationsTable extends Migration
{
    public function up()
    {
        Schema::create('mediator_applications', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id')->unsigned();
            $table->foreign('user_id')->references('user_id')->on('users')->onDelete('cascade');
            $table->string('status', 20)->default('pending');
            $table->longText('data');
            $table->string('cert_file', 64)->nullable();
            $table->text('comment')->nullable();
            $table->integer('processed_by')->unsigned()->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'submitted_at']);
            $table->index(['user_id', 'status']);
        });

        Schema::table('mediators', function (Blueprint $table) {
            $table->string('cert_file', 64)->nullable()->after('cert_date');
            $table->string('registry_url', 500)->nullable()->after('cert_file');
            $table->integer('location_id')->unsigned()->nullable()->after('registry_url');
            $table->text('languages')->nullable()->after('location_id');
            $table->text('specializations')->nullable()->after('languages');
            $table->text('about')->nullable()->after('specializations');
        });
    }

    public function down()
    {
        Schema::table('mediators', function (Blueprint $table) {
            $table->dropColumn(['cert_file', 'registry_url', 'location_id', 'languages', 'specializations', 'about']);
        });

        Schema::dropIfExists('mediator_applications');
    }
}
