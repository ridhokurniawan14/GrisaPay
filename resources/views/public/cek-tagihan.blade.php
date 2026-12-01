@php
    $rp = fn($n) => 'Rp ' . number_format((int) $n, 0, ',', '.');
    $label = [
        'lunas' => 'Lunas',
        'sebagian' => 'Sebagian',
        'belum' => 'Belum bayar',
        'tidak_ada_tagihan' => 'Tidak ada tagihan',
    ];
    $color = $brand['color'] ?: '#4f46e5';
@endphp
<!doctype html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    @if ($brand['logo'])
        <link rel="icon" href="{{ $brand['logo'] }}">
    @endif
    <script>
        document.documentElement.className = 'js'
    </script>
    <title>Cek Tagihan · {{ $brand['name'] }}</title>
    <style>
        :root {
            --c: {{ $color }};
            --bg: #f4f5fb;
            --card: rgba(255, 255, 255, .78);
            --text: #111827;
            --muted: #6b7280;
            --line: rgba(17, 24, 39, .1);
            --ok: #047857;
            --warn: #b45309;
            --bad: #be123c;
            --dot: 79, 70, 229;
            --glow: rgba(79, 70, 229, .14);
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --bg: #07070b;
                --card: rgba(24, 24, 32, .72);
                --text: #f4f4f5;
                --muted: #a1a1aa;
                --line: rgba(255, 255, 255, .1);
                --ok: #34d399;
                --warn: #fbbf24;
                --bad: #fb7185;
                --dot: 129, 140, 248;
                --glow: rgba(99, 102, 241, .22);
            }
        }

        * {
            box-sizing: border-box;
        }

        html,
        body {
            margin: 0;
            min-height: 100%;
        }

        body {
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            background: var(--bg);
            color: var(--text);
            font: 15px/1.5 system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
            overflow-x: hidden;
        }

        #net {
            position: fixed;
            inset: 0;
            width: 100%;
            height: 100%;
            z-index: 0;
        }

        .glow {
            position: fixed;
            inset: 0;
            z-index: 0;
            pointer-events: none;
            background: radial-gradient(420px circle at var(--mx, 50%) var(--my, 40%), var(--glow), transparent 70%);
        }

        main {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: 440px;
            margin: auto;
            padding: 28px 16px;
        }

        .brand {
            text-align: center;
            margin-bottom: 20px;
        }

        .brand img {
            height: 68px;
            width: auto;
            filter: drop-shadow(0 6px 18px rgba(0, 0, 0, .25));
        }

        .brand h1 {
            margin: 10px 0 2px;
            font-size: 19px;
            letter-spacing: .01em;
        }

        .brand p {
            margin: 0;
            color: var(--muted);
            font-size: 12.5px;
        }

        .card {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 20px;
            padding: 22px;
            margin-bottom: 14px;
            backdrop-filter: blur(14px) saturate(1.2);
            -webkit-backdrop-filter: blur(14px) saturate(1.2);
            box-shadow: 0 10px 40px -12px rgba(0, 0, 0, .35);
            animation: rise .5s ease both;
        }

        @keyframes rise {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: none;
            }
        }

        h2 {
            margin: 0 0 4px;
            font-size: 18px;
        }

        .muted {
            color: var(--muted);
            font-size: 13px;
        }

        label {
            display: block;
            margin: 16px 0 6px;
            font-weight: 600;
            font-size: 13.5px;
        }

        input {
            width: 100%;
            padding: 12px 14px;
            border: 1px solid var(--line);
            border-radius: 12px;
            background: rgba(127, 127, 127, .08);
            color: inherit;
            font: inherit;
            transition: border-color .15s, box-shadow .15s;
        }

        input:focus {
            outline: 0;
            border-color: var(--c);
            box-shadow: 0 0 0 4px var(--glow);
        }

        .submit-wrap {
            transition: max-height .35s ease, opacity .3s ease, transform .3s ease;
        }

        .js .submit-wrap {
            max-height: 0;
            opacity: 0;
            transform: translateY(8px);
            overflow: hidden;
            pointer-events: none;
        }

        .js .submit-wrap.on {
            max-height: 90px;
            opacity: 1;
            transform: none;
            overflow: visible;
            pointer-events: auto;
        }

        button,
        .btn {
            display: block;
            width: 100%;
            margin-top: 20px;
            padding: 13px;
            border: 0;
            border-radius: 12px;
            background: var(--c);
            color: {{ \App\Support\ReportBrand::textOn($color) }};
            font: inherit;
            font-weight: 700;
            text-align: center;
            text-decoration: none;
            cursor: pointer;
            box-shadow: 0 8px 24px -8px var(--c);
            transition: transform .15s, box-shadow .15s, filter .15s;
        }

        button:hover,
        .btn:hover {
            transform: translateY(-1px);
            filter: brightness(1.08);
            box-shadow: 0 12px 28px -8px var(--c);
        }

        button:active,
        .btn:active {
            transform: none;
        }

        .btn.ghost {
            background: var(--card);
            color: var(--text);
            border: 1px solid var(--line);
            box-shadow: none;
            margin-top: 0;
            backdrop-filter: blur(14px);
        }

        .err {
            margin-top: 14px;
            padding: 10px 12px;
            border-radius: 12px;
            background: rgba(190, 18, 60, .12);
            color: var(--bad);
            font-size: 13px;
        }

        .big {
            font-size: 30px;
            font-weight: 800;
            margin: 2px 0;
        }

        .badge {
            display: inline-block;
            padding: 2px 10px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            background: var(--line);
        }

        .badge.lunas {
            color: var(--ok);
        }

        .badge.sebagian {
            color: var(--warn);
        }

        .badge.belum {
            color: var(--bad);
        }

        .row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            padding: 12px 0;
            border-top: 1px solid var(--line);
        }

        .row:first-of-type {
            border-top: 0;
        }

        .row b {
            display: block;
        }

        .right {
            text-align: right;
        }

        footer {
            text-align: center;
            color: var(--muted);
            font-size: 12px;
            margin-top: 14px;
        }

        footer a {
            color: inherit;
        }

        @media (prefers-reduced-motion: reduce) {
            .card {
                animation: none;
            }

            button,
            .btn,
            .submit-wrap {
                transition: none;
            }
        }
    </style>
</head>

<body>
    <canvas id="net" aria-hidden="true"></canvas>
    <div class="glow" aria-hidden="true"></div>
    <main>
        <div class="brand">
            @if ($brand['logo'])
                <img src="{{ $brand['logo'] }}" alt="Logo {{ $brand['name'] }}">
            @endif
            <h1>{{ $brand['name'] }}</h1>
            @if ($brand['address'])
                <p>{{ $brand['address'] }}</p>
            @endif
        </div>

        @isset($result)
            <section class="card">
                <div class="muted">{{ $result['name'] }}@if ($result['class'])
                        · {{ $result['class'] }}
                    @endif
                </div>
                @if ($result['year'])
                    <div class="muted">{{ $result['year'] }}</div>
                @endif
                <div class="muted" style="margin-top:14px">Sisa tagihan</div>
                <div class="big">{{ $rp($result['total']['remaining']) }}</div>
                <span class="badge {{ $result['status'] }}">{{ $label[$result['status']] ?? $result['status'] }}</span>
                <div class="muted" style="margin-top:14px">Pembayaran terakhir: <b
                        style="color:var(--text)">{{ $result['last_paid_at'] ?? 'Belum ada' }}</b></div>
            </section>

            @if (count($result['categories']))
                <section class="card">
                    @foreach ($result['categories'] as $c)
                        <div class="row">
                            <div><b>{{ $c['label'] }}</b><span class="muted">Tagihan
                                    {{ $rp($c['bill'] - $c['discount']) }} · Terbayar {{ $rp($c['paid']) }}</span></div>
                            <div class="right"><b>{{ $c['remaining'] > 0 ? $rp($c['remaining']) : 'Lunas' }}</b><span
                                    class="badge {{ $c['status'] }}">{{ $label[$c['status']] ?? '' }}</span></div>
                        </div>
                    @endforeach
                </section>
            @endif

            <p class="muted" style="text-align:center">Data per {{ $result['as_of'] }}. Pembayaran dilakukan di kasir
                sekolah.</p>
            <a class="btn ghost" href="{{ route('cek-tagihan') }}">Cek siswa lain</a>
        @else
            <section class="card">
                <h2>Cek tagihan</h2>
                <p class="muted" style="margin:0">Masukkan NISN dan tanggal lahir siswa untuk melihat sisa tagihan dan
                    pembayaran terakhir.</p>

                <form method="POST" action="{{ route('cek-tagihan.check') }}" autocomplete="off">
                    @csrf
                    <label for="nisn">NISN</label>
                    <input id="nisn" name="nisn" type="text" inputmode="numeric" maxlength="10" pattern="\d{10}"
                        placeholder="10 angka" value="{{ old('nisn') }}" required autofocus>
                    <label for="birth_date">Tanggal lahir</label>
                    <input id="birth_date" name="birth_date" type="date" value="{{ old('birth_date') }}" required>

                    @if ($errors->any())
                        <div class="err" role="alert">{{ $errors->first() }}</div>
                    @endif

                    <div class="submit-wrap" id="sw"><button type="submit">Cek tagihan</button></div>
                </form>
            </section>

            @if ($kadUrl)
                <a class="btn ghost" href="{{ $kadUrl }}">Buka GrisaKAD (login siswa/guru)</a>
            @endif
        @endisset

        <footer>
            @if ($panelUrl)
                <a href="{{ $panelUrl }}" style="color:inherit">Masuk petugas</a> ·
            @endif
            {{ $brand['name'] }}
        </footer>
    </main>
    <script>
        (function() {
            var cv = document.getElementById('net'),
                cx = cv.getContext('2d'),
                still = matchMedia('(prefers-reduced-motion: reduce)').matches;
            var W, H, dpr, pts = [],
                mouse = {
                    x: -999,
                    y: -999
                },
                rgb = '79,70,229';

            function color() {
                rgb = getComputedStyle(document.documentElement).getPropertyValue('--dot').trim() || rgb;
            }

            function size() {
                dpr = Math.min(window.devicePixelRatio || 1, 2);
                W = innerWidth;
                H = innerHeight;
                cv.width = W * dpr;
                cv.height = H * dpr;
                cx.setTransform(dpr, 0, 0, dpr, 0, 0);
                var n = Math.min(W < 640 ? 45 : 95, Math.round(W * H / 14000));
                pts = [];
                for (var i = 0; i < n; i++) pts.push({
                    x: Math.random() * W,
                    y: Math.random() * H,
                    vx: (Math.random() - .5) * .35,
                    vy: (Math.random() - .5) * .35,
                    r: Math.random() * 1.4 + .9
                });
            }

            function frame() {
                cx.clearRect(0, 0, W, H);
                var L = 125,
                    M = 170,
                    i, j, p, q, dx, dy, d, a;
                for (i = 0; i < pts.length; i++) {
                    p = pts[i];
                    if (!still) {
                        p.x += p.vx;
                        p.y += p.vy;
                        if (p.x < 0 || p.x > W) p.vx *= -1;
                        if (p.y < 0 || p.y > H) p.vy *= -1;
                        dx = mouse.x - p.x;
                        dy = mouse.y - p.y;
                        d = Math.sqrt(dx * dx + dy * dy);
                        if (d < M && d > 1) {
                            p.x += dx / d * .35;
                            p.y += dy / d * .35;
                        } // tertarik pelan ke penunjuk
                    }
                    for (j = i + 1; j < pts.length; j++) {
                        q = pts[j];
                        dx = p.x - q.x;
                        dy = p.y - q.y;
                        d = dx * dx + dy * dy;
                        if (d < L * L) {
                            a = (1 - Math.sqrt(d) / L) * .35;
                            cx.strokeStyle = 'rgba(' + rgb + ',' + a + ')';
                            cx.lineWidth = 1;
                            cx.beginPath();
                            cx.moveTo(p.x, p.y);
                            cx.lineTo(q.x, q.y);
                            cx.stroke();
                        }
                    }
                    dx = mouse.x - p.x;
                    dy = mouse.y - p.y;
                    d = Math.sqrt(dx * dx + dy * dy);
                    if (d < M) {
                        a = (1 - d / M) * .8;
                        cx.strokeStyle = 'rgba(' + rgb + ',' + a + ')';
                        cx.lineWidth = 1.2;
                        cx.beginPath();
                        cx.moveTo(p.x, p.y);
                        cx.lineTo(mouse.x, mouse.y);
                        cx.stroke();
                    }
                    cx.fillStyle = 'rgba(' + rgb + ',.85)';
                    cx.beginPath();
                    cx.arc(p.x, p.y, p.r, 0, 6.2832);
                    cx.fill();
                }
                if (!still && !document.hidden) requestAnimationFrame(frame);
            }
            var f = document.getElementById('nisn'),
                b = document.getElementById('birth_date'),
                sw = document.getElementById('sw');

            function ready() {
                if (sw) sw.classList.toggle('on', /^\d{10}$/.test(f.value.trim()) && b.value !== '');
            }
            if (f && b) {
                ['input', 'change', 'keyup'].forEach(function(ev) {
                    f.addEventListener(ev, ready);
                    b.addEventListener(ev, ready);
                });
                ready();
            }

            function move(x, y) {
                mouse.x = x;
                mouse.y = y;
                document.documentElement.style.setProperty('--mx', x + 'px');
                document.documentElement.style.setProperty('--my', y + 'px');
                if (still) frame();
            }
            addEventListener('pointermove', function(e) {
                move(e.clientX, e.clientY);
            }, {
                passive: true
            });
            addEventListener('pointerleave', function() {
                mouse.x = mouse.y = -999;
            });
            addEventListener('touchend', function() {
                mouse.x = mouse.y = -999;
            }, {
                passive: true
            });
            addEventListener('resize', function() {
                size();
                if (still) frame();
            });
            document.addEventListener('visibilitychange', function() {
                if (!document.hidden && !still) requestAnimationFrame(frame);
            });
            matchMedia('(prefers-color-scheme: dark)').addEventListener('change', color);
            color();
            size();
            frame();
        })();
    </script>
</body>

</html>
