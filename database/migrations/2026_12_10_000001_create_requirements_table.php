<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('requirements', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();          // stored in documents.type
            $table->string('name');
            $table->text('purpose')->nullable();
            $table->json('checklist');                // what the registrar ticks before verifying
            $table->string('accepts')->default('any'); // any = PDF/JPG/PNG, image = JPG/PNG only
            $table->boolean('active')->default(true);
            $table->boolean('for_all')->default(true); // true = every student, false = asked from specific students
            $table->unsignedSmallInteger('sort_order')->default(0);
        });

        $rows = [
            ['form137', 'Form 137', 'Verifies the student’s academic history', 'any', 1,
                ['Learner’s name matches the PSA birth certificate', 'Grades are complete for every school year', 'Registrar’s signature and school seal are present']],
            ['psa', 'PSA Birth Certificate', 'Verifies identity, date of birth and personal details', 'any', 2,
                ['Name and birth date are clear and readable', 'Printed on PSA security paper', 'Details match what the student registered']],
            ['goodmoral', 'Good Moral Certificate', 'Documents the student’s conduct at their previous school', 'any', 3,
                ['Issued by the student’s previous school', 'Signed by the school head or guidance counselor', 'Issue date is within the current school year']],
            ['medical', 'Medical Certificate', 'Provides the health documentation required by the school', 'any', 4,
                ['Issued and signed by a licensed physician', 'States the student is fit for school', 'Issued within the last 6 months']],
            ['photo', '2x2 ID Photo', 'Used for your student ID and records', 'image', 5,
                ['Recent photo with a plain background', 'Face is clear and fully visible', 'Passport-style, with no filters or heavy edits']],
        ];
        foreach ($rows as [$key, $name, $purpose, $accepts, $order, $checklist]) {
            DB::table('requirements')->insert([
                'key' => $key, 'name' => $name, 'purpose' => $purpose, 'accepts' => $accepts,
                'sort_order' => $order, 'checklist' => json_encode($checklist, JSON_UNESCAPED_UNICODE),
                'active' => true, 'for_all' => true,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('requirements');
    }
};
