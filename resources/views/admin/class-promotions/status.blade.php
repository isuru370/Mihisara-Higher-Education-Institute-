@if ($promotion->status === \App\Models\ClassPromotion::UNDONE)
    <span class="badge bg-secondary">Undone</span>
@elseif ($promotion->status === \App\Models\ClassPromotion::DONE)
    <span class="badge bg-success">Done</span>
@else
    <span class="badge bg-warning text-dark">Starts {{ $promotion->start_date->format('Y-m-d') }}</span>
@endif
