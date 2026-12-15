{{-- Invoice-style page, shared by the sale page and the raw material purchase page. --}}
<style>
.doc-page { max-width:1040px; margin:0 auto; padding:18px 20px 60px; color:#111827; }
.doc-bar { display:flex; gap:8px; flex-wrap:wrap; justify-content:space-between; margin-bottom:14px; }
.doc-bar > div { display:flex; gap:8px; flex-wrap:wrap; }
.doc-btn { border:1px solid #d1d5db; border-radius:8px; padding:8px 14px; font-size:13px; font-weight:700; cursor:pointer; background:#fff; color:#374151; text-decoration:none; display:inline-flex; align-items:center; gap:6px; }
.doc-btn:hover { background:#f9fafb; color:#111827; text-decoration:none; }
.doc-btn-main, .doc-btn-main:hover { background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
.doc-paper { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:30px 32px; }
.doc-head { display:flex; justify-content:space-between; gap:24px; flex-wrap:wrap; padding-bottom:22px; border-bottom:2px solid #111827; }
.doc-head img { max-height:60px; max-width:200px; margin-bottom:8px; display:block; }
.doc-business { font-size:17px; font-weight:800; }
.doc-title { font-size:26px; font-weight:800; margin:0; line-height:1.2; }
.doc-right { text-align:right; }
.doc-number { font-size:15px; font-weight:700; margin:4px 0 8px; color:#374151; }
.doc-muted { font-size:13px; line-height:1.65; color:#6b7280; }
.doc-label { font-size:12px; font-weight:700; color:#6b7280; margin:0 0 5px; }
.doc-strong { font-size:15px; font-weight:800; color:#111827; }
.doc-tag { display:inline-block; font-size:12px; font-weight:700; padding:3px 11px; border-radius:20px; background:#f3f4f6; color:#374151; }
.doc-tag.paid { background:#dcfce7; color:#15803d; }
.doc-tag.partial, .doc-tag.pending { background:#fef3c7; color:#92400e; }
.doc-tag.due, .doc-tag.overdue { background:#fee2e2; color:#b91c1c; }
.doc-parties { display:grid; grid-template-columns:1.3fr 1fr; gap:28px; padding:22px 0; }
.doc-facts { width:100%; font-size:13px; align-self:start; }
.doc-facts td { padding:3px 0; vertical-align:top; }
.doc-facts td:first-child { color:#6b7280; padding-right:14px; white-space:nowrap; }
.doc-facts td:last-child { font-weight:600; text-align:right; }
.doc-sum { display:flex; flex-wrap:wrap; border:1px solid #e5e7eb; border-radius:10px; margin-bottom:24px; overflow:hidden; }
.doc-sum > div { flex:1 1 150px; padding:13px 18px; }
.doc-sum > div + div { border-left:1px solid #e5e7eb; }
.doc-sum b { display:block; font-size:18px; font-variant-numeric:tabular-nums; }
.doc-sum small { font-size:12px; font-weight:600; }
.doc-sum .is-due { background:#fef2f2; }
.doc-sum .is-due b, .doc-sum .is-due small, .doc-sum .is-due .doc-label { color:#b91c1c; }
.doc-sum .is-clear { background:#f0fdf4; }
.doc-sum .is-clear b { color:#15803d; }
.doc-h { font-size:15px; font-weight:800; margin:28px 0 8px; }
.doc-scroll { overflow-x:auto; }
.doc-page .doc-scroll table { width:100%; border-collapse:collapse; font-size:13px; margin:0; background:#fff !important; }
.doc-page .doc-scroll th { background:#f3f4f6 !important; color:#374151 !important; font-size:12px; font-weight:700; padding:9px 10px; text-align:left; border:0; white-space:nowrap; }
.doc-page .doc-scroll td { background:#fff; color:#111827; padding:10px; border:0; border-bottom:1px solid #eef0f3; vertical-align:top; }
.doc-page .doc-scroll .num { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
.doc-page .doc-scroll td:first-child { white-space:nowrap; }
.doc-page .rmp-badge { display:inline-block; }
.doc-foot { display:grid; grid-template-columns:1fr 340px; gap:28px; margin-top:16px; }
.doc-totals { width:100%; font-size:13px; align-self:start; }
.doc-totals td { padding:6px 0; }
.doc-totals td:last-child { text-align:right; font-weight:600; white-space:nowrap; font-variant-numeric:tabular-nums; }
.doc-totals .line td { border-top:1px solid #d1d5db; font-size:15px; font-weight:800; }
.doc-totals .due td { border-top:2px solid #111827; font-size:17px; font-weight:800; padding-top:9px; }
.doc-totals .due.open td { color:#b91c1c; }
.doc-note { font-size:13px; line-height:1.6; color:#374151; margin-bottom:14px; overflow-wrap:anywhere; }
@media (max-width:760px) {
    .doc-page { padding:12px 10px 50px; }
    .doc-paper { padding:18px 16px; }
    .doc-right { text-align:left; }
    .doc-parties, .doc-foot { grid-template-columns:1fr; gap:18px; }
    .doc-sum > div { border-left:0 !important; }
}
@media print {
    .doc-page .no-print, .doc-bar { display:none !important; }
    .doc-page { max-width:none; padding:0; }
    .doc-paper { border:0; padding:0; }
    .doc-right { text-align:right; }
    .doc-parties { grid-template-columns:1.3fr 1fr; }
    .doc-foot { grid-template-columns:1fr 320px; }
    .doc-page tr { break-inside:avoid; }
}
</style>
