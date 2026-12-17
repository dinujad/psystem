<style>
.pp { padding:0 20px 60px; max-width:1240px; margin:0 auto; color:#1f2937; font-size:14px; }
.pp h1 { font-size:24px; font-weight:800; color:#111827; margin:20px 0 4px; }
.pp-sub { color:#4b5563; font-size:14px; margin:0 0 16px; }
.pp-tabs { display:flex; flex-wrap:wrap; gap:4px; border-bottom:1px solid #d1d5db; margin-bottom:18px; }
.pp-tabs a { padding:10px 16px; font-weight:700; color:#4b5563; text-decoration:none; border-bottom:3px solid transparent; margin-bottom:-1px; }
.pp-tabs a:hover { color:#1d4ed8; }
.pp-tabs a.on { color:#1d4ed8; border-color:#1d4ed8; }
.pp-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:16px 18px; margin-bottom:16px; }
.pp-card h2 { font-size:16px; font-weight:800; color:#111827; margin:0 0 12px; }
.pp-tiles { display:grid; grid-template-columns:repeat(auto-fit,minmax(130px,1fr)); gap:10px; margin-bottom:16px; }
.pp-tile { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:12px 14px; }
.pp-tile b { display:block; font-size:26px; line-height:1.2; color:#111827; }
.pp-tile > span { font-size:13px; color:#4b5563; }
.pp-scroll { overflow-x:auto; }
.pp-table { width:100%; border-collapse:collapse; font-size:13px; }
.pp-table th { text-align:left; color:#4b5563; font-weight:700; padding:8px 10px; border-bottom:1px solid #d1d5db; white-space:nowrap; vertical-align:bottom; }
.pp-table td { padding:10px; border-bottom:1px solid #f0f1f3; vertical-align:middle; }
.pp-table tr:last-child td { border-bottom:0; }
.pp-table .num { text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; }
.pp-table small, .pp-dim { color:#4b5563; font-size:12px; }
.pp-state { display:inline-flex; align-items:center; gap:6px; border-radius:999px; padding:3px 11px; font-size:12px; font-weight:700; background:#f3f4f6; color:#374151; white-space:nowrap; }
.pp-state::before { content:''; width:8px; height:8px; border-radius:50%; background:#9ca3af; }
.pp-state.working { background:#e8f1fc; color:#174a87; } .pp-state.working::before { background:#2a78d6; }
.pp-state.free { background:#fef3c7; color:#78350f; } .pp-state.free::before { background:#d97706; }
.pp-state.system { background:#dcfce7; color:#14532d; } .pp-state.system::before { background:#16a34a; }
.pp-sys span { display:block; font-weight:600; color:#111827; } .pp-sys small { display:block; color:#4b5563; font-size:12px; }
.pp-sys.active span::before { content:''; display:inline-block; width:8px; height:8px; border-radius:50%; background:#16a34a; margin-right:6px; }
.pp-sys.idle span::before { content:''; display:inline-block; width:8px; height:8px; border-radius:50%; background:#d97706; margin-right:6px; }
.pp-state.break { background:#ede9fe; color:#4c1d95; } .pp-state.break::before { background:#7c3aed; }
.pp-sort { border:0; background:none; padding:0; font:inherit; color:inherit; cursor:pointer; } .pp-sort:hover { color:#1d4ed8; } th[aria-sort=descending] .pp-sort::after { content:' ↓'; } th[aria-sort=ascending] .pp-sort::after { content:' ↑'; }
.pp-btn { border:1px solid #d1d5db; background:#fff; color:#1f2937; border-radius:8px; padding:7px 13px; font-size:13px; font-weight:700; cursor:pointer; white-space:nowrap; text-decoration:none; display:inline-block; }
.pp-btn:hover { border-color:#1d4ed8; color:#1d4ed8; text-decoration:none; }
.pp-btn.main { background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
.pp-btn.main:hover { background:#1e40af; color:#fff; }
.pp-strip { position:relative; height:18px; min-width:200px; background:#f9fafb; border-radius:4px; overflow:hidden; }
.pp-strip i { position:absolute; top:0; bottom:0; border-right:1px solid #fff; box-sizing:border-box; }
.pp-job { background:#2a78d6; } .pp-todo { background:#eb6834; } .pp-free { background:#d1d5db; } .pp-system { background:#4ade80; } .pp-break { background:repeating-linear-gradient(45deg,#a78bfa,#a78bfa 3px,#ddd6fe 3px,#ddd6fe 6px); }
.pp-legend { display:flex; flex-wrap:wrap; gap:14px; font-size:12px; color:#4b5563; margin:8px 0 0; }
.pp-legend i { display:inline-block; width:12px; height:12px; border-radius:3px; margin-right:5px; vertical-align:-2px; }
.pp-stars { color:#b45309; letter-spacing:1px; white-space:nowrap; } .pp-stars em { color:#d1d5db; font-style:normal; }
.pp-bar { height:8px; background:#eef0f3; border-radius:4px; overflow:hidden; min-width:90px; } .pp-bar i { display:block; height:100%; background:#2a78d6; border-radius:4px; }
.pp-alerts { margin:0; padding:0; list-style:none; } .pp-alerts li { padding:7px 0; border-top:1px solid #f0f1f3; } .pp-alerts li:first-child { border-top:0; }
.pp-secs { display:grid; grid-template-columns:repeat(auto-fit,minmax(230px,1fr)); gap:12px; }
.pp-sec { border:1px solid #e5e7eb; border-radius:10px; padding:12px 14px; } .pp-sec h3 { font-size:14px; font-weight:800; margin:0 0 6px; color:#111827; }
.pp-sec ul { list-style:none; padding:0; margin:8px 0 0; } .pp-sec li { display:flex; gap:8px; align-items:center; justify-content:space-between; padding:6px 0; border-top:1px solid #f0f1f3; font-size:13px; }
.pp-bad { color:#b91c1c; font-weight:700; }
.pp-good { color:#166534; font-weight:700; }
.pp-ot { display:inline-block; margin-top:4px; border-radius:999px; padding:2px 9px; font-size:11px; font-weight:800; background:#7c2d12; color:#fff; white-space:nowrap; }
.pp-pill { display:inline-block; border-radius:999px; padding:2px 9px; font-size:12px; font-weight:700; background:#f3f4f6; color:#374151; white-space:nowrap; }
.pp-pill.red { background:#fee2e2; color:#991b1b; } .pp-pill.green { background:#dcfce7; color:#14532d; } .pp-pill.amber { background:#fef3c7; color:#78350f; } .pp-pill.blue { background:#e8f1fc; color:#174a87; }
.pp-row { display:flex; flex-wrap:wrap; gap:10px; justify-content:space-between; align-items:center; padding:10px 0; border-top:1px solid #f0f1f3; }
.pp-row:first-of-type { border-top:0; }
.pp-in { border:1px solid #9ca3af; border-radius:8px; padding:6px 9px; font-size:13px; background:#fff; color:#111827; height:34px; }
.pp-load { position:relative; height:10px; background:#eef0f3; border-radius:5px; overflow:hidden; min-width:120px; } .pp-load i { display:block; height:100%; border-radius:5px; background:#2a78d6; } .pp-load i.over { background:#b91c1c; } .pp-load i.near { background:#d97706; }
.pp-grade { display:inline-block; width:34px; height:34px; line-height:34px; text-align:center; border-radius:8px; font-weight:800; font-size:18px; color:#fff; background:#4b5563; } .pp-grade.A { background:#166534; } .pp-grade.B { background:#1d4ed8; } .pp-grade.C { background:#b45309; } .pp-grade.D { background:#b91c1c; }
.pp-cards { display:grid; grid-template-columns:repeat(auto-fill,minmax(300px,1fr)); gap:14px; }
.pp-kv { display:grid; grid-template-columns:1fr auto; gap:4px 12px; font-size:13px; } .pp-kv span { color:#4b5563; } .pp-kv b { text-align:right; font-variant-numeric:tabular-nums; }
.pp-filter { display:flex; flex-wrap:wrap; gap:10px; align-items:end; margin-bottom:16px; }
.pp-filter label { font-size:12px; font-weight:700; color:#4b5563; margin:0; } .pp-filter select, .pp-filter input { display:block; margin-top:4px; border:1px solid #9ca3af; border-radius:8px; padding:8px 10px; font-size:14px; background:#fff; color:#111827; min-width:150px; height:40px; }
.pp-top { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:12px; margin-bottom:16px; }
.pp-place { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:16px; } .pp-place.first { border:2px solid #b45309; }
.pp-place strong { font-size:17px; color:#111827; display:block; }
.pp-empty { text-align:center; color:#4b5563; padding:24px; }
@media (max-width:640px) { .pp { padding:0 12px 50px; } .pp-tabs a { padding:9px 10px; font-size:13px; } .pp-filter label, .pp-filter select, .pp-filter input { width:100%; } }
@media print { .pp-tabs, .pp-filter, .pp-btn { display:none !important; } }
</style>
