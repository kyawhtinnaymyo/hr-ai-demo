@extends('layouts.demo')

@section('title', 'Review policy (demo)')

@push('styles')
<style>
    textarea { width: 100%; box-sizing: border-box; min-height: 520px; padding: 10px; border: 1px solid #d1d5db; border-radius: 8px; font-family: ui-monospace, "Noto Sans Myanmar", "Padauk", monospace; font-size: 14px; line-height: 1.5; }
    dl { display: grid; grid-template-columns: 140px 1fr; gap: 4px 12px; font-size: 14px; }
    dt { color: #6b7280; }
</style>
@endpush

@section('content')
    <h1>Review: {{ $doc->title }}</h1>
    <div class="note">{{ $company }} · <a href="/policies">Back to the policy list</a></div>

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
    @if ($doc->extraction === 'ocr')
        <div class="warn">
            <strong>This text was read by OCR.</strong> Myanmar fonts are often misread, and whole sections can be missing.
            Compare it with the original page by page, especially numbers (days, dates), before you approve.
        </div>
    @endif
    @if ($doc->status !== 'live' && $doc->indexed_at)
        <div class="warn">An older version of this file is still live. It is replaced only when you approve this one.</div>
    @endif

    <dl>
        <dt>File</dt><dd>{{ $doc->file_name }}</dd>
        <dt>Who can see it</dt><dd>{{ ['all' => 'Everyone', 'managers' => 'Supervisors and HR', 'hr' => 'HR only'][$doc->visibility] ?? $doc->visibility }}</dd>
        <dt>Effective date</dt><dd>{{ $doc->effective_date ? $doc->effective_date->toDateString() : '-' }}</dd>
        <dt>Status</dt><dd>{{ $doc->status === 'live' ? 'Live' : 'Needs review' }}</dd>
    </dl>

    <form method="POST" action="/policies/{{ $doc->id }}/approve">
        @csrf
        <p class="note">Keep the lines like <code>&lt;!-- page 2 --&gt;</code>: they tell the assistant which page a rule is on. Start each section with a heading such as <code>## 4.1 Casual Leave</code>.</p>
        <textarea name="extracted_text" spellcheck="false">{{ old('extracted_text', $doc->extracted_text) }}</textarea>
        <p>
            <button type="submit">{{ $doc->status === 'live' ? 'Save and re-publish' : 'Approve and publish' }}</button>
            <a class="btn light" href="/policies">Cancel</a>
        </p>
    </form>
@endsection
