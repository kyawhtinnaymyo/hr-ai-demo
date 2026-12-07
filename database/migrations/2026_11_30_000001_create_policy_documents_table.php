<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('title');
            $table->string('file_name');                              // the key in the search index, per company
            $table->string('stored_path')->nullable();                // private storage, never served directly
            $table->string('visibility', 10)->default('all');         // all, managers, hr
            $table->date('effective_date')->nullable();
            $table->string('status', 15)->default('needs_review');    // needs_review, live
            $table->string('extraction', 10)->default('text');        // how the text was read: text or ocr
            $table->longText('extracted_text')->nullable();           // with <!-- page N --> markers, editable in review
            $table->text('error')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamp('indexed_at')->nullable();              // set while a version is live in the search index
            $table->timestamps();

            $table->unique(['company_id', 'file_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_documents');
    }
};
