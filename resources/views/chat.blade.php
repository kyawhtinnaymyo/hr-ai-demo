@extends('layouts.demo')

@section('title', 'HR Lite AI assistant (demo)')

@push('styles')
<style>
    body { max-width: 860px; }
    .users { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 16px; }
    .users a { padding: 4px 10px; border: 1px solid #d1d5db; border-radius: 999px; font-size: 13px; text-decoration: none; color: #374151; }
    .users a.active { background: #1f2937; color: #fff; border-color: #1f2937; }
    #log { border: 1px solid #e5e7eb; border-radius: 8px; padding: 12px; min-height: 240px; max-height: 480px; overflow-y: auto; background: #fafafa; }
    .msg { margin: 10px 0; white-space: pre-wrap; line-height: 1.5; }
    .me { text-align: right; }
    .me span { background: #dbeafe; padding: 6px 10px; border-radius: 10px; display: inline-block; }
    .bot span { background: #fff; border: 1px solid #e5e7eb; padding: 6px 10px; border-radius: 10px; display: inline-block; }
    details { font-size: 12px; color: #4b5563; margin-top: 4px; }
    pre { background: #f3f4f6; padding: 8px; border-radius: 6px; overflow-x: auto; white-space: pre-wrap; }
    form { display: flex; gap: 8px; margin-top: 12px; }
    input[type=text] { flex: 1; padding: 10px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 15px; }
    button { padding: 10px 16px; font-size: 15px; }
    button:disabled { opacity: .5; cursor: wait; }
</style>
@endpush

@section('content')
    <h1>HR Lite AI assistant (demo, fake data)</h1>
    <div class="note">
        You are logged in as <strong>{{ $user->name }}</strong> (role {{ $user->role }}, company {{ $user->company_id }}).
        Switch user to see how roles and companies limit what the assistant can see.
    </div>

    @if ($user->role === 'HR')
        <div class="note"><a href="/policies">Open the policy portal</a> to upload policies for company {{ $user->company_id }}.</div>
    @endif

    <div class="users">
        @foreach ($users as $u)
            <a href="/?as={{ $u->id }}" class="{{ $u->id === $user->id ? 'active' : '' }}">{{ $u->name }} · co.{{ $u->company_id }}</a>
        @endforeach
    </div>

    <div id="log"></div>

    <form id="form">
        <input type="text" id="message" placeholder="Ask in Myanmar or English, e.g. How many annual leave days do I have left?" autocomplete="off" maxlength="500">
        <button type="submit" id="send">Send</button>
    </form>

    <script>
        const log = document.getElementById('log');
        const form = document.getElementById('form');
        const input = document.getElementById('message');
        const send = document.getElementById('send');
        const csrf = document.querySelector('meta[name="csrf-token"]').content;

        function add(kind, text, tools) {
            const wrap = document.createElement('div');
            wrap.className = 'msg ' + kind;
            const span = document.createElement('span');
            span.textContent = text;
            wrap.appendChild(span);
            if (tools && tools.length) {
                const d = document.createElement('details');
                const s = document.createElement('summary');
                s.textContent = 'Tools used (' + tools.length + ')';
                const pre = document.createElement('pre');
                pre.textContent = JSON.stringify(tools, null, 2);
                d.appendChild(s);
                d.appendChild(pre);
                wrap.appendChild(d);
            }
            log.appendChild(wrap);
            log.scrollTop = log.scrollHeight;
        }

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const message = input.value.trim();
            if (!message) return;
            add('me', message);
            input.value = '';
            send.disabled = true;
            try {
                const res = await fetch('/chat', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ message }),
                });
                const data = await res.json();
                if (!res.ok) { add('bot', 'Error: ' + (data.error || data.message || res.status), data.tools); }
                else { add('bot', data.answer || '(empty answer)', data.tools); }
            } catch (err) {
                add('bot', 'Error: ' + err.message);
            } finally {
                send.disabled = false;
                input.focus();
            }
        });
    </script>
@endsection
