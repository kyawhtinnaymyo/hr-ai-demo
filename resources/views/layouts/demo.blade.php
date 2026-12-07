<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'HR Lite AI assistant (demo)')</title>
    <style>
        body { font-family: system-ui, "Noto Sans Myanmar", "Padauk", sans-serif; max-width: 980px; margin: 24px auto; padding: 0 16px; color: #1f2937; }
        h1 { font-size: 20px; margin-bottom: 4px; }
        .note { color: #6b7280; font-size: 13px; margin-bottom: 16px; }
        .ok { background: #ecfdf5; border: 1px solid #a7f3d0; padding: 8px 12px; border-radius: 6px; margin-bottom: 12px; }
        .err { background: #fef2f2; border: 1px solid #fecaca; padding: 8px 12px; border-radius: 6px; margin-bottom: 12px; color: #991b1b; }
        .warn { background: #fffbeb; border: 1px solid #fde68a; padding: 8px 12px; border-radius: 6px; margin-bottom: 12px; }
        button, .btn { padding: 8px 14px; border: 0; border-radius: 6px; background: #1f2937; color: #fff; font-size: 14px; cursor: pointer; text-decoration: none; display: inline-block; }
        button.danger { background: #b91c1c; }
        button.light, .btn.light { background: #fff; color: #1f2937; border: 1px solid #d1d5db; }
        form.inline { display: inline; }
    </style>
    @stack('styles')
</head>
<body>
@yield('content')
</body>
</html>
