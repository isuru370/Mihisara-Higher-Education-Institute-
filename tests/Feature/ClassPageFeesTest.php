<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Add / Edit Class: categories, fees and fee options on the class page.
 */
class ClassPageFeesTest extends TestCase
{
    use RefreshDatabase;

    private int $teacherId;
    private int $gradeId;
    private int $subjectId;
    private int $theory;
    private int $paper;

    protected function setUp(): void
    {
        parent::setUp();

        $now = now();
        $typeId = DB::table('user_types')->insertGetId(['name' => 'Admin', 'code' => 'ADMIN', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $user = new User();
        $user->forceFill(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'secret-pass', 'is_active' => true, 'user_type_id' => $typeId])->save();
        $this->actingAs($user);

        $this->gradeId = DB::table('grades')->insertGetId(['grade_name' => '10', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $this->subjectId = DB::table('subjects')->insertGetId(['subject_name' => 'Maths', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $this->teacherId = DB::table('teachers')->insertGetId([
            'custom_id' => 'TC001', 'email' => 'teacher@example.com', 'mobile' => '0700000001',
            'nic' => '900000000V', 'full_name' => 'Teacher One', 'initials' => 'T',
            'bday' => '1990-01-01', 'gender' => 'male', 'address1' => 'Negombo', 'bank_branch_id' => 1,
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->theory = DB::table('class_categories')->insertGetId(['category_name' => 'Theory', 'code' => 'THEORY', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $this->paper = DB::table('class_categories')->insertGetId(['category_name' => 'Paper', 'code' => 'PAPER', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function classData(array $fees): array
    {
        return [
            'class_name' => 'Maths 10', 'class_type' => 'offline', 'medium' => 'Sinhala',
            'teacher_id' => $this->teacherId, 'grade_id' => $this->gradeId, 'subject_id' => $this->subjectId,
            'teacher_percentage' => 80, 'organizer_percentage' => 0, 'institution_percentage' => 20,
            'is_active' => 1, 'fees' => $fees,
        ];
    }

    public function test_the_class_is_made_with_its_categories_fees_and_options(): void
    {
        $this->get('/admin/student-classes/create')->assertOk()->assertSee('Categories &amp; fees', false);

        $this->post('/admin/student-classes', $this->classData([
            ['category_id' => $this->theory, 'default' => 0, 'options' => [
                ['label' => 'Standard', 'fee' => 1000],
                ['label' => 'Sibling', 'fee' => 800],
            ]],
            ['category_id' => $this->paper, 'default' => 0, 'options' => [['label' => 'Standard', 'fee' => 500]]],
        ]))->assertRedirect('/admin/student-classes')->assertSessionHasNoErrors();

        $classId = DB::table('student_classes')->where('class_name', 'Maths 10')->value('id');

        // the class fee = the default option
        $theory = DB::table('class_category_fees')->where('student_class_id', $classId)->where('class_category_id', $this->theory)->first();
        $this->assertEquals(1000, $theory->fee);
        $this->assertEquals(500, DB::table('class_category_fees')->where('student_class_id', $classId)->where('class_category_id', $this->paper)->value('fee'));

        $options = DB::table('class_category_fee_options')->where('class_category_fee_id', $theory->id)->orderBy('id')->get();
        $this->assertSame(['Standard', 'Sibling'], $options->pluck('label')->all());
        $this->assertEquals([1, 0], $options->pluck('is_default')->map(fn ($v) => (int) $v)->all());
        $this->assertEquals(800, $options[1]->fee);
    }

    public function test_a_new_class_with_fees_is_ongoing_and_the_list_toggles_it(): void
    {
        // the "Ongoing Class" box is not ticked: adding the fees makes it ongoing
        $this->post('/admin/student-classes', $this->classData([
            ['category_id' => $this->theory, 'default' => 0, 'options' => [['label' => 'Standard', 'fee' => 1000]]],
        ]))->assertRedirect('/admin/student-classes')->assertSessionHasNoErrors();

        $classId = DB::table('student_classes')->where('class_name', 'Maths 10')->value('id');
        $this->assertEquals(1, DB::table('student_classes')->where('id', $classId)->value('is_ongoing'));

        $this->get('/admin/student-classes')->assertOk()
            ->assertSee(route('admin.student-classes.toggleOngoing', $classId), false);

        $this->patch(route('admin.student-classes.toggleOngoing', $classId))->assertSessionHas('success');
        $this->assertEquals(0, DB::table('student_classes')->where('id', $classId)->value('is_ongoing'));

        $this->patch(route('admin.student-classes.toggleOngoing', $classId))->assertSessionHas('success');
        $this->assertEquals(1, DB::table('student_classes')->where('id', $classId)->value('is_ongoing'));
        // editing the class keeps it ongoing (the form's box is read only)
        $feeId = DB::table('class_category_fees')->where('student_class_id', $classId)->value('id');
        $optionId = DB::table('class_category_fee_options')->where('class_category_fee_id', $feeId)->value('id');
        $this->put('/admin/student-classes/' . $classId, $this->classData([
            ['id' => $feeId, 'category_id' => $this->theory, 'default' => 0, 'options' => [['id' => $optionId, 'label' => 'Standard', 'fee' => 1200]]],
        ]))->assertSessionHasNoErrors();
        $this->assertEquals(1, DB::table('student_classes')->where('id', $classId)->value('is_ongoing'));
    }

    public function test_a_class_needs_a_category_with_a_fee(): void
    {
        $this->post('/admin/student-classes', $this->classData([]))->assertSessionHasErrors('fees');

        $this->post('/admin/student-classes', $this->classData([
            ['category_id' => $this->theory, 'options' => [['label' => 'Standard', 'fee' => 1000]]],
            ['category_id' => $this->theory, 'options' => [['label' => 'Standard', 'fee' => 900]]],
        ]))->assertSessionHasErrors('fees.1.category_id');

        $this->assertSame(0, DB::table('student_classes')->count());
    }

    public function test_edit_changes_fees_adds_a_category_and_switches_an_option_off(): void
    {
        $this->post('/admin/student-classes', $this->classData([
            ['category_id' => $this->theory, 'default' => 0, 'options' => [
                ['label' => 'Standard', 'fee' => 1000],
                ['label' => 'Sibling', 'fee' => 800],
            ]],
        ]));
        $classId = DB::table('student_classes')->value('id');
        $fee = DB::table('class_category_fees')->where('student_class_id', $classId)->first();
        [$standard, $sibling] = DB::table('class_category_fee_options')->where('class_category_fee_id', $fee->id)->orderBy('id')->pluck('id')->all();

        $this->get("/admin/student-classes/{$classId}/edit")->assertOk()->assertSee('Sibling');

        $this->put("/admin/student-classes/{$classId}", $this->classData([
            ['id' => $fee->id, 'category_id' => $this->theory, 'is_active' => 1, 'default' => 0, 'options' => [
                ['id' => $standard, 'label' => 'Standard', 'fee' => 1200, 'is_active' => 1],
                ['id' => $sibling, 'label' => 'Sibling', 'fee' => 800, 'is_active' => 0],
            ]],
            ['category_id' => $this->paper, 'default' => 0, 'options' => [['label' => 'Standard', 'fee' => 600]]],
        ]))->assertRedirect('/admin/student-classes')->assertSessionHasNoErrors();

        $this->assertEquals(1200, DB::table('class_category_fees')->where('id', $fee->id)->value('fee'));
        $this->assertEquals(1200, DB::table('class_category_fee_options')->where('id', $standard)->value('fee'));
        $this->assertFalse((bool) DB::table('class_category_fee_options')->where('id', $sibling)->value('is_active'));
        $this->assertSame(2, DB::table('class_category_fee_options')->where('class_category_fee_id', $fee->id)->count());
        $this->assertEquals(600, DB::table('class_category_fees')->where('student_class_id', $classId)->where('class_category_id', $this->paper)->value('fee'));
    }

    public function test_an_old_class_fee_without_options_shows_as_standard_on_edit(): void
    {
        $classId = DB::table('student_classes')->insertGetId([
            'class_name' => 'Old class', 'class_type' => 'offline', 'medium' => 'Sinhala', 'is_active' => true,
            'teacher_id' => $this->teacherId, 'subject_id' => $this->subjectId, 'grade_id' => $this->gradeId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('class_category_fees')->insert(['student_class_id' => $classId, 'class_category_id' => $this->theory, 'fee' => 1500, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $this->get("/admin/student-classes/{$classId}/edit")->assertOk()->assertSee('value="1500"', false)->assertSee('value="Standard"', false);

        // saving the class without touching fees (no fees sent) works as before
        $data = $this->classData([]);
        unset($data['fees']);
        $data['class_name'] = 'Old class';
        $this->put("/admin/student-classes/{$classId}", $data)->assertSessionHasNoErrors();
        $this->assertEquals(1500, DB::table('class_category_fees')->where('student_class_id', $classId)->value('fee'));
    }
}
