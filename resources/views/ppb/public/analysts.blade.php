<!doctype html>
<html lang="zh-Hant">
<head>
    @include('ppb.partials.favicon')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>分析師列表</title>
    <style>
        body { margin: 0; background: #f5f7fb; color: #18314b; font-family: system-ui, sans-serif; }
        main { max-width: 60rem; margin: auto; padding: 1.5rem; }
        ul { display: grid; grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr)); gap: 1rem; padding: 0; list-style: none; }
        li { background: white; padding: 1rem; border-radius: .5rem; overflow-wrap: anywhere; }
    </style>
</head>
<body>
<main>
    <h1>分析師列表</h1>
    <a href="{{ route('ppb.public.ranking') }}">戰績排行榜</a>
    <ul>
        @forelse ($names as $name)
            <li>{{ $name }}</li>
        @empty
            <li>目前沒有分析師</li>
        @endforelse
    </ul>
</main>
</body>
</html>
