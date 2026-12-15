<style>
.dlv { max-width:1180px; margin:0 auto; padding:18px 20px 60px; color:#111827; font-size:14px; }
.dlv-head { display:flex; align-items:flex-start; justify-content:space-between; flex-wrap:wrap; gap:12px; margin-bottom:16px; }
.dlv-head h1 { font-size:22px; font-weight:800; margin:0; }
.dlv-muted { color:#6b7280; font-size:13px; line-height:1.5; }
.dlv-actions { display:flex; gap:8px; flex-wrap:wrap; }
.dlv-btn { border:1px solid #d1d5db; border-radius:8px; padding:9px 15px; font-size:13px; font-weight:700; cursor:pointer; background:#fff; color:#374151; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; gap:6px; }
.dlv-btn:hover { background:#f9fafb; color:#111827; text-decoration:none; }
.dlv-btn.main, .dlv-btn.main:hover { background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
.dlv-btn:disabled { opacity:.5; cursor:not-allowed; }
.dlv-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:20px; margin-bottom:14px; }
.dlv-card h2 { font-size:15px; font-weight:800; margin:0 0 14px; }
.dlv-note { border:1px solid #fcd34d; background:#fffbeb; color:#78350f; border-radius:10px; padding:11px 14px; margin-bottom:14px; font-size:13px; line-height:1.5; }
.dlv-note.bad { border-color:#fca5a5; background:#fef2f2; color:#991b1b; }
.dlv-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:14px; }
.dlv-grid .wide { grid-column:1 / -1; }
.dlv-field { margin:0; font-size:12px; font-weight:700; color:#4b5563; display:block; }
.dlv-field small { display:block; font-weight:400; color:#6b7280; margin-top:4px; line-height:1.4; }
.dlv input[type=text], .dlv input[type=number], .dlv input[type=search], .dlv select, .dlv textarea { display:block; width:100%; margin-top:5px; border:1px solid #d1d5db; border-radius:8px; padding:9px 11px; font-size:14px; font-weight:400; background:#fff; color:#111827; }
.dlv input:focus, .dlv select:focus, .dlv textarea:focus { outline:2px solid #93c5fd; border-color:#1d4ed8; }
.dlv textarea { min-height:70px; resize:vertical; }
.dlv-tabs { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:14px; }
.dlv-tabs a { padding:8px 14px; border-radius:8px; font-size:13px; font-weight:700; color:#4b5563; background:#fff; border:1px solid #e5e7eb; text-decoration:none; }
.dlv-tabs a.on { background:#1e3a8a; border-color:#1e3a8a; color:#fff; }
.dlv-tag { display:inline-block; padding:3px 10px; border-radius:20px; font-size:12px; font-weight:700; background:#f3f4f6; color:#374151; white-space:nowrap; }
.dlv-tag.pending { background:#fef3c7; color:#92400e; }
.dlv-tag.transit { background:#dbeafe; color:#1d4ed8; }
.dlv-tag.delivered { background:#dcfce7; color:#15803d; }
.dlv-tag.failed { background:#fee2e2; color:#b91c1c; }
.dlv-tag.printworks { background:#ffe4e6; color:#be123c; }
.dlv-tag.safetysign { background:#fef3c7; color:#7c4a03; }
.dlv-scroll { overflow-x:auto; }
.dlv-table { width:100%; border-collapse:collapse; font-size:13px; }
.dlv-table th { text-align:left; font-size:12px; color:#4b5563; background:#f3f4f6; padding:10px 12px; white-space:nowrap; }
.dlv-table td { padding:11px 12px; border-bottom:1px solid #eef0f3; vertical-align:top; }
.dlv-table .num { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
.dlv-table a { color:#1d4ed8; font-weight:700; }
.dlv-facts { width:100%; font-size:13px; }
.dlv-facts td { padding:6px 0; vertical-align:top; }
.dlv-facts td:first-child { color:#6b7280; padding-right:16px; white-space:nowrap; }
.dlv-facts td:last-child { text-align:right; font-weight:600; overflow-wrap:anywhere; }
.dlv-facts .sum td { border-top:1px solid #d1d5db; font-weight:800; color:#111827; }
</style>
