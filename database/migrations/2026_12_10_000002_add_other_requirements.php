<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Other requirements": documents the registrar asks for (from one student or from everyone)
 * and documents a student adds on their own. They live in the same requirements table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requirements', function (Blueprint $table) {
            $table->string('kind')->default('main');           // main | request (registrar asked) | student (student added)
            $table->boolean('required')->default(true);        // only required ones count for progress and clearance
            $table->foreignId('applicant_id')->nullable()->constrained()->cascadeOnDelete(); // null = every student
            $table->timestamp('created_at')->nullable();
        });

        // The 2x2 ID photo is no longer a default requirement. The registrar can request it when needed.
        DB::table('requirements')->where('key', 'photo')->update(['active' => false]);
    }

    public function down(): void
    {
        DB::table('requirements')->where('key', 'photo')->update(['active' => true]);
        DB::table('requirements')->where('kind', '!=', 'main')->delete();
        Schema::table('requirements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('applicant_id');
            $table->dropColumn(['kind', 'required', 'created_at']);
        });
    }
};
