{{-- "Categories & fees" of the Add / Edit Class page --}}
@php
    $blocks = old('fees', $feeBlocks ?? []);
    if (!$isEdit && empty($blocks)) {
        $blocks = [['category_id' => '', 'default' => 0, 'options' => [['label' => 'Standard', 'fee' => '']]]];
    }
@endphp
<div class="col-12">
    <div class="section-card p-4">
        <h6 class="section-title">
            <i class="bi bi-cash-coin me-2"></i> Categories &amp; fees
        </h6>
        <p class="text-muted small mb-3">
            Add each category of the class (Theory, Revision, Paper...) with its fee. Add more fees for a category
            when some students pay a different amount (e.g. <strong>Standard 1000</strong>, <strong>Sibling 800</strong>):
            the <strong>Default</strong> one is the class fee; the others are chosen when a student is enrolled.
        </p>

        @error('fees')<div class="alert alert-danger py-2">{{ $message }}</div>@enderror

        <div id="fee-blocks" data-next="{{ count($blocks) }}">
            @foreach (array_values($blocks) as $i => $block)
                @include('admin.student_classes.partials.fee-block', ['i' => $i, 'block' => $block])
            @endforeach
        </div>

        <button type="button" class="btn btn-outline-primary custom-btn mt-3" id="add-fee-block">
            <i class="bi bi-plus-lg me-1"></i> Add category
        </button>
    </div>
</div>

<template id="fee-block-template">
    @include('admin.student_classes.partials.fee-block', ['i' => '__I__', 'block' => ['category_id' => '', 'default' => 0, 'options' => [['label' => 'Standard', 'fee' => '']]]])
</template>
<template id="fee-option-template">
    @include('admin.student_classes.partials.fee-option', ['i' => '__I__', 'j' => '__J__', 'option' => ['label' => '', 'fee' => ''], 'checked' => false])
</template>

@push('styles')
<style>
    .fee-block { border: 1px solid #e2e8f0; border-radius: 18px; padding: 1rem; margin-bottom: .85rem; background: #f8fafc; }
    .fee-block.is-off, .fee-option.is-off { opacity: .55; }
</style>
@endpush

@push('scripts')
<script>
(function () {
    const blocks = document.getElementById('fee-blocks');
    if (!blocks) return;

    const blockTemplate = document.getElementById('fee-block-template').innerHTML;
    const optionTemplate = document.getElementById('fee-option-template').innerHTML;

    document.getElementById('add-fee-block').addEventListener('click', function () {
        const i = Number(blocks.dataset.next);
        blocks.dataset.next = i + 1;
        blocks.insertAdjacentHTML('beforeend', blockTemplate.replaceAll('__I__', i));
    });

    blocks.addEventListener('click', function (e) {
        const addOption = e.target.closest('[data-add-option]');
        if (addOption) {
            const block = addOption.closest('.fee-block');
            const list = block.querySelector('.fee-options');
            const j = Number(list.dataset.next);
            list.dataset.next = j + 1;
            list.insertAdjacentHTML('beforeend', optionTemplate.replaceAll('__I__', block.dataset.index).replaceAll('__J__', j));
            return;
        }

        const removeOption = e.target.closest('[data-remove-option]');
        if (removeOption) {
            const list = removeOption.closest('.fee-options');
            if (list.querySelectorAll('.fee-option').length > 1) {
                const row = removeOption.closest('.fee-option');
                const wasDefault = row.querySelector('input[type=radio]').checked;
                row.remove();
                if (wasDefault) list.querySelector('input[type=radio]').checked = true;
            }
            return;
        }

        const removeBlock = e.target.closest('[data-remove-block]');
        if (removeBlock) {
            removeBlock.closest('.fee-block').remove();
        }
    });

    blocks.addEventListener('change', function (e) {
        if (e.target.matches('[data-block-active]')) {
            e.target.closest('.fee-block').classList.toggle('is-off', !e.target.checked);
        }
        if (e.target.matches('[data-option-active]')) {
            e.target.closest('.fee-option').classList.toggle('is-off', !e.target.checked);
        }
    });
})();
</script>
@endpush
