<style>
  .dm { --r:#DC2626; --rs:#991b1b; --e:#172033; --g:#5b6577; --f:#f7f8fa; --t:#e4e7ec; color:var(--e); }
  .dm-tete { background:linear-gradient(135deg,var(--rs),var(--r)); color:#fff; padding:34px 0 28px; }
  .dm-tete h1 { font-family:'Anton',sans-serif; font-weight:400; font-size:clamp(25px,5vw,38px); letter-spacing:.5px; margin:0; overflow-wrap:anywhere; }
  .dm-tete p { margin:8px 0 0; font-size:14.5px; color:rgba(255,255,255,.9); }
  .dm-tete a { color:#fff; font-size:13px; }
  .dm-wrap { max-width:1000px; margin:auto; padding:0 16px; }
  .dm-corps { background:var(--f); padding:24px 0 52px; }
  .dm-deux { display:grid; gap:18px; grid-template-columns:minmax(0,1fr) 310px; align-items:start; }
  .dm-bloc { background:#fff; border:1px solid var(--t); border-radius:14px; padding:20px; margin-bottom:16px; }
  .dm-bloc h2 { font-size:16px; font-weight:800; margin:0 0 14px; }
  .dm-form { display:flex; gap:9px; background:#fff; border:1px solid var(--t); border-radius:14px; padding:9px; }
  .dm-form input { flex:1; min-width:0; border:0; font:inherit; font-size:17px; padding:10px 12px; color:var(--e); background:#fff; }
  .dm-bouton { border:0; cursor:pointer; font:inherit; font-weight:800; font-size:14.5px; background:var(--r); color:#fff; border-radius:10px; padding:12px 20px; text-decoration:none; display:inline-block; text-align:center; }
  .dm-bouton:hover { background:var(--rs); color:#fff; }
  .dm-bouton:disabled { opacity:.6; cursor:progress; }
  .dm-exts { display:flex; flex-wrap:wrap; gap:8px; margin:14px 0 0; }
  .dm-ext { border:1px solid var(--t); background:#fff; border-radius:9px; padding:7px 12px; font-size:13px; color:var(--g); }
  .dm-ext strong { color:var(--e); }
  .dm-res { display:flex; align-items:center; gap:14px; background:#fff; border:1px solid var(--t); border-radius:12px; padding:14px 18px; margin-bottom:9px; }
  .dm-res > div:first-child { flex:1; min-width:0; }
  .dm-res strong { font-size:17px; overflow-wrap:anywhere; }
  .dm-res small { display:block; font-size:13px; color:var(--g); }
  .dm-res.pris strong { color:#7b8494; }
  .dm-prix { text-align:right; font-size:13px; color:var(--g); white-space:nowrap; }
  .dm-prix b { display:block; color:var(--e); font-size:16px; }
  .dm-grille { display:grid; gap:14px; grid-template-columns:1fr 1fr; }
  .dm-large { grid-column:1/-1; }
  .dm-champ label, .dm-champ legend { display:block; font-size:13.5px; font-weight:700; margin-bottom:6px; padding:0; }
  .dm-champ input:not([type=radio]):not([type=checkbox]), .dm-champ select { width:100%; box-sizing:border-box; font:inherit; font-size:16px; color:var(--e); background:#fff; border:1px solid var(--t); border-radius:10px; padding:11px 13px; }
  .dm :is(input,select,a,button):focus-visible { outline:2px solid var(--r); outline-offset:2px; }
  .dm-aide { display:block; font-weight:400; font-size:12.5px; color:var(--g); margin-top:3px; }
  .dm-err { color:var(--r); font-size:13px; font-weight:600; margin:5px 0 0; }
  .dm-alerte { background:#fffbeb; border:1px solid #fde68a; color:#92400e; border-radius:12px; padding:13px 15px; font-size:14px; line-height:1.6; margin-bottom:16px; }
  .dm-moyens { display:grid; gap:9px; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); }
  .dm-champ label.dm-moyen { display:flex; align-items:center; gap:10px; border:1px solid var(--t); border-radius:10px; padding:12px; cursor:pointer; margin:0; }
  .dm-champ label.dm-moyen:has(input:checked) { border-color:var(--r); background:#fef2f2; }
  .dm-moyen small { display:block; font-weight:800; color:var(--rs); }
  .dm-panneau { margin-top:12px; background:var(--f); border:1px solid var(--t); border-radius:12px; padding:14px 16px; font-size:14px; line-height:1.6; }
  .dm-panneau img { display:block; max-width:190px; margin-top:10px; border-radius:10px; }
  .dm-ligne { display:flex; justify-content:space-between; gap:12px; font-size:14px; padding:6px 0; color:var(--g); }
  .dm-ligne strong { color:var(--e); text-align:right; overflow-wrap:anywhere; }
  .dm-total { border-top:1px solid var(--t); margin-top:8px; padding-top:12px; font-size:16px; }
  .dm-total strong { font-size:20px; }
  .dm-cote .dm-bouton { width:100%; margin-top:14px; }
  @media (max-width:820px) { .dm-deux { grid-template-columns:1fr; } }
  @media (max-width:560px) { .dm-grille { grid-template-columns:1fr; } .dm-res { flex-wrap:wrap; } .dm-res > div:first-child { flex-basis:100%; } .dm-prix { text-align:left; flex:1; } }
</style>
