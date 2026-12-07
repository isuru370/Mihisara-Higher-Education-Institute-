@extends('layouts.app')

@section('title', 'Promotion #' . $promotion->id)
@section('page-title', 'Promote Class')

@include('admin.class-promotions.styles')

@section('content')
    <div class="promo-page">
        <div class="promo-hero">
            <div>
                <span class="badge bg-primary mb-2">Promotion #{{ $promotion->id }}</span>
                <h4>{{ $promotion->from_class_name }} → {{ $promotion->to_class_name }}</h4>
                <p class="mb-2 text-muted">
                    New class from {{ $promotion->start_date->format('Y-m-d') }}
                    (schedule until {{ $promotion->schedule_until->format('Y-m-d') }})
                    · by {{ $promotion->promotedBy->name ?? '-' }} on {{ $promotion->created_at->format('Y-m-d h:i A') }}
                    @if ($promotion->undone_at)
                        · <strong>Undone</strong> {{ $promotion->undone_at->format('Y-m-d h:i A') }} by {{ $promotion->undoneBy->name ?? '-' }}
                    @endif
                </p>
                @include('admin.class-promotions.status', ['promotion' => $promotion])
            </div>
            <div class="d-flex gap-2 align-items-center flex-wrap">
                <a href="{{ route('admin.class-promotions.index') }}" class="btn btn-outline-secondary custom-btn"><i class="bi bi-arrow-left me-1"></i> Back</a>
                @if ($promotion->status !== \App\Models\ClassPromotion::UNDONE)
                    @if ($details['undo_blocker'])
                        <span class="text-muted small">{{ $details['undo_blocker'] }}</span>
                    @else
                        <form method="POST" action="{{ route('admin.class-promotions.undo', $promotion) }}" class="d-inline"
                            data-confirm="Undo? The new class is removed and the old class, its students and schedule are as before."
                            onsubmit="return confirm(this.dataset.confirm);">
                            @csrf
                            <button type="submit" class="btn btn-warning custom-btn"><i class="bi bi-arrow-counterclockwise me-1"></i> Undo</button>
                        </form>
                    @endif
                @endif
            </div>
        </div>

        @if ($promotion->status === \App\Models\ClassPromotion::SCHEDULED)
            <div class="alert alert-info" data-persist-alert="true">
                Until {{ $promotion->start_date->copy()->subDay()->format('Y-m-d') }} the old class goes on as usual (attendance, payments).
                On {{ $promotion->start_date->format('Y-m-d') }} it closes by itself and the students' grade changes.
            </div>
        @endif

        <div class="row g-3 mb-4">
            @foreach ([
                ['Students moved', 'moved'],
                ['Students left (not moved)', 'left'],
                ['Grades changed', 'grade_changes'],
                ['Schedule days', 'schedules'],
                ['New class days', 'sessions'],
                ['Old class days cancelled', 'cancelled'],
            ] as [$label, $key])
                <div class="col-6 col-lg-4">
                    <div class="stat-box">
                        <div class="label">{{ $label }}</div>
                        <div class="value">{{ number_format($promotion->total($key)) }}</div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="promo-card">
            <div class="card-head"><h5><i class="bi bi-calendar-week text-primary me-1"></i> Schedule of the new class</h5></div>
            <div class="table-responsive">
                <table class="table align-middle mb-0 promo-table">
                    <thead><tr><th>Day</th><th>Time</th><th>Hall</th><th>Category</th><th>From</th><th>Until</th></tr></thead>
                    <tbody>
                        @forelse ($details['schedules'] as $s)
                            <tr>
                                <td class="fw-semibold">{{ ucfirst($s->class_day) }}</td>
                                <td>{{ substr($s->start_time, 0, 5) }} – {{ substr($s->end_time, 0, 5) }}</td>
                                <td>{{ $s->hall_name ?? '-' }}</td>
                                <td>{{ $s->category_name }}</td>
                                <td>{{ substr($s->start_date, 0, 10) }}</td>
                                <td>{{ substr($s->end_date, 0, 10) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-4">No schedule was made (add it on the Class Schedule page).</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        @foreach ([['Moved to the new class', 'moved', 'text-success'], ['Left (not moved)', 'left', 'text-warning']] as [$title, $key, $color])
            <div class="promo-card">
                <div class="card-head"><h5><i class="bi bi-people-fill {{ $color }} me-1"></i> {{ $title }} ({{ $details[$key]->count() }})</h5></div>
                <div class="table-responsive" style="max-height:480px; overflow:auto">
                    <table class="table align-middle mb-0 promo-table">
                        <thead><tr><th>#</th><th>Student ID</th><th>Name</th><th>Grade now</th></tr></thead>
                        <tbody>
                            @forelse ($details[$key]->values() as $i => $s)
                                <tr>
                                    <td>{{ $i + 1 }}</td>
                                    <td class="fw-semibold">{{ $s->custom_id }}</td>
                                    <td>{{ $s->initial_name }}</td>
                                    <td>{{ $s->grade_name }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-center text-muted py-4">None.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endforeach
    </div>
@endsection
