@extends('layouts.app')

@section('title', 'Promote Class')
@section('page-title', 'Promote Class')

@include('admin.class-promotions.styles')

@section('content')
    <div class="promo-page">
        <div class="promo-hero">
            <div>
                <h4>Promote Class</h4>
                <p class="mb-0 text-muted">
                    New year: e.g. "Aa class - Grade 9" goes on as "Aa class - Grade 10". A new class is made from a start date
                    (same fees and schedule) with the students you tick; the old class stays as it was, so old reports and
                    receipts still say Grade 9.
                </p>
            </div>
        </div>

        <div class="promo-card">
            <div class="card-head">
                <div>
                    <h5><i class="bi bi-1-circle-fill text-primary me-1"></i> Which class?</h5>
                    <p>Next you choose the new name, grade, start date, students and schedule.</p>
                </div>
            </div>
            <div class="card-body">
                <form method="GET" action="{{ route('admin.class-promotions.create') }}" class="row g-3 align-items-end">
                    <div class="col-lg-9">
                        <label class="form-label fw-semibold">Class</label>
                        <input type="search" class="form-control custom-input mb-2" placeholder="Search class, grade or teacher" oninput="filterOptions(this)">
                        <select name="class_id" id="classSelect" class="form-select" size="8" required>
                            @foreach ($classes as $class)
                                <option value="{{ $class->id }}">
                                    {{ $class->class_name }} · {{ $class->grade_name }} · {{ $class->teacher }} · {{ $class->students }} students
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-lg-3 text-lg-end">
                        <button type="submit" class="btn btn-primary custom-btn">Next <i class="bi bi-arrow-right"></i></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="promo-card">
            <div class="card-head">
                <div>
                    <h5><i class="bi bi-clock-history text-primary me-1"></i> History</h5>
                    <p>Every promotion, who did it, and undo</p>
                </div>
                <span class="badge bg-primary">{{ $history->total() }} promotions</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 promo-table">
                    <thead>
                        <tr>
                            <th>#</th><th>Old class</th><th>New class</th><th>Starts</th>
                            <th class="text-center">Students</th><th>By</th><th>Status</th><th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($history as $p)
                            <tr>
                                <td>{{ $p->id }}</td>
                                <td>{{ $p->from_class_name }}</td>
                                <td class="fw-semibold">{{ $p->to_class_name }}</td>
                                <td>{{ $p->start_date->format('Y-m-d') }}</td>
                                <td class="text-center">{{ $p->total('moved') }}</td>
                                <td>{{ $p->promotedBy->name ?? '-' }}</td>
                                <td>@include('admin.class-promotions.status', ['promotion' => $p])</td>
                                <td class="text-center">
                                    <a href="{{ route('admin.class-promotions.show', $p) }}" class="btn btn-sm btn-outline-primary"><i class="bi bi-eye"></i> View</a>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="text-center text-muted py-4">No class has been promoted yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($history->hasPages())
                <div class="card-body">{{ $history->links() }}</div>
            @endif
        </div>
    </div>

    <script>
        function filterOptions(input) {
            const q = input.value.toLowerCase();
            document.querySelectorAll('#classSelect option').forEach(function (option) {
                option.hidden = !option.textContent.toLowerCase().includes(q);
            });
        }
    </script>
@endsection
