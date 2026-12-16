<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Робот IQOTBot — IQOT</title>
    <meta name="description" content="IQOTBot — робот мониторинга цен сервиса IQOT: что он делает, как ограничить или запретить ему доступ к сайту.">
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;600;800&display=swap" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Manrope', sans-serif; background: #0f1117; color: #9ca3af; line-height: 1.7; padding: 2rem 1rem; }
        .container { max-width: 800px; margin: 0 auto; background: #161a22; border-radius: 20px; border: 1px solid rgba(255, 255, 255, 0.08); padding: 3rem; }
        h1 { color: #fff; font-size: 2.2rem; line-height: 1.25; margin-bottom: 1rem; font-weight: 800; }
        h2 { color: #fff; font-size: 1.25rem; margin: 2rem 0 .6rem; font-weight: 600; }
        p, ul { margin-bottom: .8rem; }
        ul { padding-left: 1.4rem; }
        a { color: #10b981; }
        pre { background: #0a0c10; color: #e5e7eb; border-radius: 10px; padding: 1rem; margin-bottom: .8rem; overflow-x: auto; font-size: .9rem; }
        @media (max-width: 600px) { .container { padding: 1.5rem; } h1 { font-size: 1.7rem; } }
    </style>
</head>
<body>
    <div class="container">
        <h1>Робот IQOTBot</h1>
        <p>IQOTBot — робот сервиса <a href="{{ route('landing') }}">IQOT</a>. Он читает открытые страницы товаров на сайтах поставщиков: название, артикул, цену и наличие. По этим данным сервис находит поставщиков и отслеживает цены для закупщиков.</p>
        <p>Робот представляется так:</p>
        <pre>{{ config('monitoring.user_agent') }}</pre>

        <h2>Правила обхода</h2>
        <ul>
            <li>Соблюдаем robots.txt, включая <code>Crawl-delay</code> и <code>Request-rate</code>. Если robots.txt не открывается, на сайт не заходим.</li>
            <li>Делаем паузу между страницами не меньше 1 секунды, обычно 4 секунды.</li>
            <li>Загружаем не больше {{ (int) config('monitoring.fetch.site_per_day') }} страниц с одного сайта в сутки.</li>
            <li>Если сайт закрыл роботу доступ или перестал отвечать, останавливаем обход.</li>
        </ul>

        <h2>Как ограничить или запретить обход</h2>
        <p>Добавьте в robots.txt:</p>
        <pre>User-agent: IQOTBot
Disallow: /</pre>
        <p>Чтобы робот ходил реже, укажите паузу в секундах:</p>
        <pre>User-agent: IQOTBot
Crawl-delay: 30</pre>
        <p>Изменения в robots.txt робот учитывает в течение 12 часов.</p>

        <h2>Связаться с нами</h2>
        <p>Если робот мешает работе сайта, напишите на <a href="mailto:info@iqot.ru">info@iqot.ru</a> и укажите адрес сайта. Мы остановим обход.</p>
    </div>
</body>
</html>
