@extends('layouts.demo')

@section('title', 'Policy portal (demo)')

@push('styles')
<style>
    h2 { font-size: 16px; margin-top: 28px; }
    .box { border: 1px solid #e5e7eb; border-radius: 8px; padding: 14px; background: #fafafa; }
    label { display: block; font-size: 13px; margin: 10px 0 4px; }
    input[type=text], input[type=date], select, input[type=file] { padding: 8px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 14px; width: 100%; box-sizing: border-box; }
    .row { display: grid; grid-template-columns: 2fr 1fr 1fr; gap: 12px; }
    table { width: 100%; border-collapse: collapse; font-size: 14px; }
    th, td { text-align: left; padding: 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    .badge { padding: 2px 8px; border-radius: 999px; font-size: 12px; }
    .live { background: #d1fae5; color: #065f46; }
    .review { background: #fef3c7; color: #92400e; }
</style>
@endpush

@section('content')
    <h1>Policy portal (demo)</h1>
    <div class="note">
        {{ $user->name }} · <strong>{{ $company }}</strong> (company {{ $user->company_id }}) ·
        You can only see and manage this company's policies. <a href="/">Back to chat</a>
    </div>

    @if (session('notice'))
        <div class="ok">{{ session('notice') }}</div>
    @endif
    @if ($errors->any())
        <div class="err">
            @foreach ($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif

    <h2>Upload a policy</h2>
    <div class="box">
        <form method="POST" action="/policies" enctype="multipart/form-data">
            @csrf
            <label for="file">File (PDF, .md or .txt, up to 10 MB)</label>
            <input type="file" id="file" name="file" required accept=".pdf,.md,.txt">
            <div class="row">
                <div>
                    <label for="title">Title (optional)</label>
                    <input type="text" id="title" name="title" maxlength="150" value="{{ old('title') }}" placeholder="Leave policy 2026">
                </div>
                <div>
                    <label for="visibility">Who can see it</label>
                    <select id="visibility" name="visibility">
                        <option value="all">Everyone</option>
                        <option value="managers">Supervisors and HR</option>
                        <option value="hr">HR only</option>
                    </select>
                </div>
                <div>
                    <label for="effective_date">Effective date</label>
                    <input type="date" id="effective_date" name="effective_date" value="{{ old('effective_date') }}">
                </div>
            </div>
            <p class="note">The text is read from the file and shown to you first. Nothing is searchable until you approve it. Uploading the same file name again makes a new version; the old one stays live until you approve the new one.</p>
            <button type="submit">Upload and review</button>
        </form>
    </div>

    <h2>Policies of {{ $company }}</h2>
    @if ($documents->isEmpty())
        <p class="note">No policies yet.</p>
    @else
        <table>
            <thead>
                <tr><th>Title</th><th>File</th><th>Who can see</th><th>Effective</th><th>Status</th><th></th></tr>
            </thead>
            <tbody>
                @foreach ($documents as $d)
                    <tr>
                        <td>{{ $d->title }}</td>
                        <td>{{ $d->file_name }}</td>
                        <td>{{ ['all' => 'Everyone', 'managers' => 'Supervisors and HR', 'hr' => 'HR only'][$d->visibility] ?? $d->visibility }}</td>
                        <td>{{ $d->effective_date ? $d->effective_date->toDateString() : '-' }}</td>
                        <td>
                            @if ($d->status === 'live')
                                <span class="badge live">Live</span>
                            @else
                                <span class="badge review">Needs review</span>
                                @if ($d->indexed_at)
                                    <div class="note">An older version is still live.</div>
                                @endif
                            @endif
                            @if ($d->extraction === 'ocr')
                                <div class="note">Read by OCR: check carefully.</div>
                            @endif
                        </td>
                        <td>
                            <a class="btn light" href="/policies/{{ $d->id }}">{{ $d->status === 'live' ? 'View / edit' : 'Review' }}</a>
                            <form class="inline" method="POST" action="/policies/{{ $d->id }}/delete" onsubmit="return confirm('Delete this policy? It will stop being searchable.')">
                                @csrf
                                <button type="submit" class="danger">Delete</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endsection
