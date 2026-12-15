<style>
.cb input[type=date], .cb input[type=file] { display:block; width:100%; margin-top:5px; border:1px solid #d1d5db; border-radius:8px; padding:8px 11px; font-size:14px; font-weight:400; background:#fff; color:#111827; }
.cb-filter { padding:14px 16px; }
.cb-period { display:inline-flex; flex-wrap:wrap; background:#f3f4f6; border-radius:9px; padding:3px; margin-bottom:12px; }
.cb-period a { padding:7px 14px; border-radius:7px; font-size:13px; font-weight:700; color:#4b5563; text-decoration:none; }
.cb-period a.on { background:#fff; color:#1d4ed8; box-shadow:0 1px 2px rgba(0,0,0,.12); }
.cb-form { display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end; }
.cb-form label { margin:0; font-size:12px; font-weight:700; color:#4b5563; flex:1 1 140px; max-width:220px; }
.cb-title { display:flex; align-items:center; justify-content:center; gap:14px; margin:4px 0 14px; }
.cb-title h2 { font-size:17px; font-weight:800; margin:0; text-align:center; }
.cb-title .dlv-btn { padding:4px 13px; font-size:18px; line-height:1.2; }
.cb-sums { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:12px; margin-bottom:14px; }
.cb-sums div { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:13px 16px; }
.cb-sums span { display:block; font-size:12px; font-weight:700; color:#6b7280; }
.cb-sums b { font-size:20px; font-weight:800; font-variant-numeric:tabular-nums; }
.cb-sums .in b, .cb td.in { color:#15803d; }
.cb-sums .out b, .cb td.out { color:#b91c1c; }
.cb-sums .final { background:#1e3a8a; border-color:#1e3a8a; color:#fff; }
.cb-sums .final span { color:#dbeafe; }
.cb-book { padding:0; overflow:hidden; }
.cb-book .dlv-table { min-width:760px; }
.cb-book .dlv-table td { padding:9px 12px; }
.cb-day td { background:#eef2ff; font-weight:800; color:#1e3a8a; }
.cb-total td { border-top:2px solid #1e3a8a; border-bottom:0; font-weight:800; }
.cb .dlv-tag { font-size:11px; padding:1px 8px; }
.cb-sub { color:#6b7280; font-size:12px; line-height:1.45; overflow-wrap:anywhere; }
.cb-link { background:none; border:0; padding:0; color:#1d4ed8; font-size:12px; font-weight:700; cursor:pointer; }
.cb-link.red { color:#b91c1c; }
.cb-link:hover { text-decoration:underline; }
.cb-empty { padding:34px 20px; text-align:center; color:#6b7280; }
.cb-two { display:grid; grid-template-columns:repeat(auto-fit,minmax(320px,1fr)); gap:14px; align-items:start; }
.cb-two .dlv-btn { margin-top:14px; }
.cb-title .dlv-tag { vertical-align:middle; font-size:12px; padding:3px 10px; }
.cb-red { color:#b91c1c; font-weight:700; }
.cb tr.cb-bad td { background:#fef2f2; }
.cb-problems { border-color:#fca5a5; }
.cb-problems h2 { color:#b91c1c; }
.cb-inline { display:flex; gap:6px; align-items:center; }
.cb-inline select { margin:0 !important; min-width:140px; }
.cb-inline .dlv-btn { margin:0; }
.cb-count { border:1px solid #e5e7eb; border-radius:10px; padding:13px 15px; margin-bottom:12px; }
.cb-count.cb-off { border-color:#f87171; background:#fef2f2; }
.cb-count-head { display:flex; justify-content:space-between; align-items:center; gap:10px; }
.cb-count .dlv-field { margin-top:10px; }
.dlv input.cb-big { font-size:20px; font-weight:800; }
.cb-notes { margin-top:10px; }
.cb-notes summary { color:#1d4ed8; font-size:12px; font-weight:700; cursor:pointer; }
.cb-notes > div { display:grid; grid-template-columns:repeat(auto-fill,minmax(88px,1fr)); gap:8px; margin-top:8px; }
.cb-notes label { font-size:12px; font-weight:700; color:#4b5563; margin:0; }
.cb-check { display:flex; align-items:flex-start; gap:8px; font-size:13px; font-weight:400; color:#374151; margin:10px 0 0; cursor:pointer; }
.cb-check input { margin:2px 0 0; }
.cb-sign { display:none; }
.cb-assign .cb-inline { flex-wrap:wrap; gap:12px; margin-top:10px; }
.cb-assign .cb-check { margin:0; font-weight:700; }
.dlv .cb-assign .cb-inline select { width:240px; max-width:100%; }
@media print {
    .cb { max-width:none; padding:0; }
    .cb .no-print { display:none !important; }
    .cb .dlv-card, .cb-sums div { border-color:#9ca3af; break-inside:auto; }
    .cb .dlv-scroll { overflow:visible; }
    .cb-book .dlv-table { min-width:0; }
    .cb-sums { grid-template-columns:repeat(4,1fr); }
    .cb-sums .final { background:#fff; color:#111; border-color:#111; }
    .cb-sums .final span { color:#374151; }
    .cb-sign { display:flex; justify-content:space-between; margin-top:60px; }
    .cb-sign span { border-top:1px solid #111; padding-top:6px; width:200px; text-align:center; font-size:12px; }
    .cb tr { break-inside:avoid; }
    .cb a { color:inherit; text-decoration:none; }
}
</style>
