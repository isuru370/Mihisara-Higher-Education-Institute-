<?php

namespace App\Services;

use App\Models\StudentClass;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Categories, fees and fee options of a class, from the Add / Edit Class
 * page ("Categories & fees").
 *
 * One block per category:
 *   fees[i][id]            saved class_category_fees id (edit)
 *   fees[i][category_id]   class_categories id
 *   fees[i][is_active]     0 / 1
 *   fees[i][default]       index of the default option
 *   fees[i][options][j][id|label|fee|is_active]
 *
 * The class fee (class_category_fees.fee) is the default option's fee, so
 * everything that reads the class fee keeps working. A student enrolled with
 * an option pays that option's fee.
 *
 * Saved categories and options are not deleted here: they are switched off
 * (students and payments may use them).
 */
class ClassFeeBlockService
{
    public static function rules(bool $required): array
    {
        return [
            'fees' => [$required ? 'required' : 'nullable', 'array', $required ? 'min:1' : 'min:0'],
            'fees.*.id' => ['nullable', 'integer'],
            'fees.*.category_id' => ['required', 'integer', 'distinct', 'exists:class_categories,id'],
            'fees.*.is_active' => ['nullable', 'boolean'],
            'fees.*.default' => ['nullable', 'integer', 'min:0'],
            'fees.*.options' => ['required', 'array', 'min:1'],
            'fees.*.options.*.id' => ['nullable', 'integer'],
            'fees.*.options.*.label' => ['required', 'string', 'max:150'],
            'fees.*.options.*.fee' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'fees.*.options.*.is_active' => ['nullable', 'boolean'],
        ];
    }

    public static function messages(): array
    {
        return [
            'fees.required' => 'Add at least one category with its fee.',
            'fees.min' => 'Add at least one category with its fee.',
            'fees.*.category_id.required' => 'Choose a category for each fee.',
            'fees.*.category_id.distinct' => 'A category can be added only once.',
            'fees.*.options.required' => 'Each category needs at least one fee.',
            'fees.*.options.*.label.required' => 'Each fee needs a name (e.g. Standard).',
            'fees.*.options.*.fee.required' => 'Each fee needs an amount.',
        ];
    }

    /** Save the blocks of a class (inside the caller's transaction). */
    public function save(StudentClass $class, array $blocks): void
    {
        $now = now();

        foreach (array_values($blocks) as $i => $block) {
            $options = array_values($block['options'] ?? []);
            $default = min(max((int) ($block['default'] ?? 0), 0), count($options) - 1);
            $active = array_key_exists('is_active', $block) ? (bool) $block['is_active'] : true;

            $fee = $this->feeRow($class, $block, $i);
            $baseFee = (float) $options[$default]['fee'];

            if ($fee) {
                DB::table('class_category_fees')->where('id', $fee->id)->update([
                    'fee' => $baseFee,
                    'is_active' => $active,
                    'deleted_at' => null,
                    'updated_at' => $now,
                ]);
                $feeId = $fee->id;
            } else {
                $feeId = DB::table('class_category_fees')->insertGetId([
                    'student_class_id' => $class->id,
                    'class_category_id' => (int) $block['category_id'],
                    'fee' => $baseFee,
                    'is_active' => $active,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            foreach ($options as $j => $option) {
                $data = [
                    'label' => trim($option['label']),
                    'fee' => (float) $option['fee'],
                    'is_default' => $j === $default,
                    'is_active' => $j === $default
                        ? true
                        : (array_key_exists('is_active', $option) ? (bool) $option['is_active'] : true),
                    'updated_at' => $now,
                ];

                $id = (int) ($option['id'] ?? 0);
                $saved = $id ? DB::table('class_category_fee_options')
                    ->where('id', $id)->where('class_category_fee_id', $feeId)->exists() : false;

                if ($saved) {
                    DB::table('class_category_fee_options')->where('id', $id)->update($data);
                } else {
                    DB::table('class_category_fee_options')->insert($data + [
                        'class_category_fee_id' => $feeId,
                        'created_at' => $now,
                    ]);
                }
            }
        }
    }

    /** The class's saved row for this block (also one deleted earlier: the unique key keeps it). */
    private function feeRow(StudentClass $class, array $block, int $i): ?object
    {
        if (!empty($block['id'])) {
            $row = DB::table('class_category_fees')
                ->where('id', (int) $block['id'])->where('student_class_id', $class->id)->first();

            if (!$row) {
                throw ValidationException::withMessages(["fees.$i.id" => 'This category is not in this class.']);
            }

            return $row;
        }

        return DB::table('class_category_fees')
            ->where('student_class_id', $class->id)
            ->where('class_category_id', (int) $block['category_id'])
            ->first();
    }

    /** Blocks for the Edit page (saved categories with all their options). */
    public function blocksFor(StudentClass $class): array
    {
        $fees = DB::table('class_category_fees')
            ->where('student_class_id', $class->id)->whereNull('deleted_at')
            ->orderBy('id')->get();

        $options = DB::table('class_category_fee_options')
            ->whereIn('class_category_fee_id', $fees->pluck('id'))->whereNull('deleted_at')
            ->orderBy('id')->get()->groupBy('class_category_fee_id');

        return $fees->map(function ($fee) use ($options) {
            $list = ($options[$fee->id] ?? collect())->map(fn ($o) => [
                'id' => $o->id,
                'label' => $o->label,
                'fee' => (float) $o->fee,
                'is_active' => (bool) $o->is_active,
                'is_default' => (bool) $o->is_default,
            ])->values();

            // a class fee made before fee options: shown as its "Standard" fee
            if ($list->isEmpty()) {
                $list = collect([['id' => null, 'label' => 'Standard', 'fee' => (float) $fee->fee, 'is_active' => true, 'is_default' => true]]);
            }

            $default = $list->search(fn ($o) => $o['is_default']);

            return [
                'id' => $fee->id,
                'category_id' => $fee->class_category_id,
                'is_active' => (bool) $fee->is_active,
                'default' => $default === false ? 0 : $default,
                'options' => $list->all(),
            ];
        })->all();
    }
}
