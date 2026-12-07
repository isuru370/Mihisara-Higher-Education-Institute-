{{-- One fee of a category: "Standard 1000", "Sibling 800"... (the ticked one is the class fee) --}}
@php
    $savedOption = !empty($option['id']);
    $optionActive = (bool) ($option['is_active'] ?? true);
@endphp
<div class="fee-option d-flex gap-2 align-items-center flex-wrap mt-2 {{ $optionActive ? '' : 'is-off' }}" data-option="{{ $j }}">
    @if ($savedOption)
        <input type="hidden" name="fees[{{ $i }}][options][{{ $j }}][id]" value="{{ $option['id'] }}">
    @endif
    <div class="form-check m-0" title="The class fee (default)">
        <input type="radio" class="form-check-input" name="fees[{{ $i }}][default]" value="{{ $j }}" id="fee-default-{{ $i }}-{{ $j }}" {{ $checked ? 'checked' : '' }}>
        <label class="form-check-label small" for="fee-default-{{ $i }}-{{ $j }}">Default</label>
    </div>
    <input type="text" name="fees[{{ $i }}][options][{{ $j }}][label]" value="{{ $option['label'] ?? '' }}"
           class="form-control custom-input @error("fees.$i.options.$j.label") is-invalid @enderror" style="max-width: 220px" placeholder="Name (e.g. Standard)" maxlength="150" required>
    <div class="input-group" style="max-width: 200px">
        <span class="input-group-text">Rs.</span>
        <input type="number" name="fees[{{ $i }}][options][{{ $j }}][fee]" value="{{ $option['fee'] ?? '' }}"
               class="form-control @error("fees.$i.options.$j.fee") is-invalid @enderror" min="0" step="0.01" placeholder="0.00" required>
    </div>
    @if ($savedOption)
        <div class="form-check form-switch m-0">
            <input type="hidden" name="fees[{{ $i }}][options][{{ $j }}][is_active]" value="0">
            <input type="checkbox" class="form-check-input" name="fees[{{ $i }}][options][{{ $j }}][is_active]" value="1" data-option-active id="opt-active-{{ $i }}-{{ $j }}" {{ $optionActive ? 'checked' : '' }}>
            <label class="form-check-label small" for="opt-active-{{ $i }}-{{ $j }}">Active</label>
        </div>
    @else
        <button type="button" class="btn btn-sm btn-outline-secondary" data-remove-option title="Remove"><i class="bi bi-x-lg"></i></button>
    @endif
</div>
