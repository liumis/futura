<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->string('category', 40)->default('employee');
            $table->text('description')->nullable();
            $table->json('fields');
            $table->timestamps();
        });

        $now = now();

        DB::table('document_templates')->insert([
            [
                'key' => 'leave_request_prasymas',
                'name' => 'Leave request (Prašymas)',
                'category' => 'employee',
                'description' => 'Bilingual leave / absence request PDF. Placeholders: {{days_phrase}}, {{from}}, {{to}}, {{leave_type}}, {{salary_month}}.',
                'fields' => json_encode([
                    'addressee_lt' => 'Direktoriui',
                    'addressee_en' => 'To the Director',
                    'title_lt_annual' => 'DĖL KASMETINIŲ ATOSTOGŲ',
                    'title_en_annual' => 'FOR ANNUAL LEAVE',
                    'title_lt_other' => 'DĖL: {{leave_type}}',
                    'title_en_other' => 'REGARDING: {{leave_type}}',
                    'body_lt_annual' => 'Prašau suteikti man kasmetines atostogas {{days_phrase}}, nuo {{from}} iki {{to}} imtinai.',
                    'body_en_annual' => 'Please grant me annual leave for {{days_phrase}}, from {{from}} to {{to}} inclusive.',
                    'body_lt_other' => 'Prašau suteikti man {{leave_type}} {{days_phrase}}, nuo {{from}} iki {{to}} imtinai.',
                    'body_en_other' => 'Please grant me {{leave_type}} for {{days_phrase}}, from {{from}} to {{to}} inclusive.',
                    'payment_with_salary_lt' => 'Atostoginius, prašau išmokėti kartu su {{salary_month}} mėn. atlyginimu.',
                    'payment_with_salary_en' => 'Please pay the holiday pay together with the {{salary_month}} salary.',
                    'payment_before_leave_lt' => 'Atostoginius, prašau išmokėti prieš atostogas.',
                    'payment_before_leave_en' => 'Please pay the holiday pay before the leave starts.',
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'key' => 'leave_request_isakymas',
                'name' => 'Leave order (Įsakymas)',
                'category' => 'employee',
                'description' => 'Bilingual leave / absence order PDF. Placeholders: {{employee}}, {{position}}, {{leave_type}}, {{from}}, {{to}}.',
                'fields' => json_encode([
                    'heading_lt' => 'Įsakymas',
                    'heading_en' => 'Order',
                    'intro_lt' => 'Vadovaudamasis Lietuvos Respublikos darbo kodeksu ir įmonės vidaus tvarka, ĮSAKAU:',
                    'intro_en' => 'In accordance with the Labour Code of the Republic of Lithuania and the company\'s internal rules, I HEREBY ORDER:',
                    'point1_lt' => '1. Suteikti darbuotojui {{employee}}{{position_suffix}} {{leave_type}} nuo {{from}} iki {{to}} (imtinai).',
                    'point1_en' => '1. To grant employee {{employee}}{{position_suffix}} {{leave_type}} from {{from}} to {{to}} (inclusive).',
                    'point2_lt' => '2. Personalo / buhalterijos tarnybai užtikrinti šio įsakymo vykdymą.',
                    'point2_en' => '2. The HR / accounting department shall ensure the execution of this order.',
                    'position_suffix_lt' => ' ({{position}})',
                    'position_suffix_en' => ' ({{position}})',
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('document_templates');
    }
};
