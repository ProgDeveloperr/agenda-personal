(() => {
  const $ = id => document.getElementById(id);
  const back = $('backBtn');
  back.addEventListener('click', event => {
    try {
      const prev = new URL(document.referrer);
      if (history.length > 1 && prev.origin === location.origin && prev.pathname !== '/sistema.php') {
        event.preventDefault();
        history.back();
      }
    } catch (_) { /* El enlace normal vuelve al inicio. */ }
  });
  addEventListener('keydown', e => { if (e.key === 'Escape') back.click(); });
  const n = new Date(), p = x => String(x).padStart(2, '0');
  $('ref').textContent = `REF 403-${n.getFullYear()}${p(n.getMonth()+1)}${p(n.getDate())}-${p(n.getHours())}${p(n.getMinutes())}${p(n.getSeconds())}`;

  /* ---------- Cielo estrellado ---------- */
  const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const cv = $('sky'), ctx = cv.getContext('2d');
  if (!ctx) return;
  const tints = ['255,255,255', '205,212,255', '190,178,255', '170,240,228'];
  let W = 0, H = 0, stars = [], shoots = [], mx = 0, my = 0, tx = 0, ty = 0, last = 0, next = 1500;
  function resize() {
    const dpr = Math.min(devicePixelRatio || 1, 2);
    W = innerWidth; H = innerHeight;
    cv.width = W * dpr; cv.height = H * dpr;
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    stars = Array.from({ length: Math.min(800, Math.round(W * H / 2300)) }, () => {
      const z = Math.random();
      return { x: Math.random() * W, y: Math.random() * H, z, r: z * z * 1.5 + .25, tw: Math.random() * 6.28, sp: .6 + Math.random() * 1.8,
               c: tints[Math.random() < .72 ? 0 : 1 + Math.floor(Math.random() * 3)] };
    });
    if (reduce) draw(0);
  }
  function draw(t) {
    ctx.clearRect(0, 0, W, H);
    for (const s of stars) {
      const a = reduce ? .8 : .35 + .65 * Math.sin(s.tw + t * .001 * s.sp) ** 2;
      const x = ((s.x + tx * s.z * 16) % W + W) % W, y = ((s.y + ty * s.z * 16) % H + H) % H;
      ctx.fillStyle = `rgba(${s.c},${(a * (.35 + .65 * s.z)).toFixed(3)})`;
      ctx.beginPath(); ctx.arc(x, y, s.r, 0, 6.283); ctx.fill();
    }
    if (reduce) return;
    if (t - last > next) { shoots.push({ x: W * (.4 + Math.random() * .6), y: Math.random() * H * .3, vx: -(7 + Math.random() * 5), vy: 3 + Math.random() * 2.5, l: 0, m: 55 + Math.random() * 40 }); last = t; next = 3000 + Math.random() * 5000; }
    for (let i = shoots.length - 1; i >= 0; i--) {
      const s = shoots[i]; s.x += s.vx; s.y += s.vy; s.l++;
      const q = s.l / s.m, al = q < .2 ? q / .2 : 1 - (q - .2) / .8, ex = s.x - s.vx * 14, ey = s.y - s.vy * 14;
      const g = ctx.createLinearGradient(s.x, s.y, ex, ey);
      g.addColorStop(0, `rgba(255,255,255,${al.toFixed(3)})`); g.addColorStop(1, 'rgba(160,150,255,0)');
      ctx.strokeStyle = g; ctx.lineWidth = 1.6; ctx.lineCap = 'round';
      ctx.beginPath(); ctx.moveTo(s.x, s.y); ctx.lineTo(ex, ey); ctx.stroke();
      if (s.l >= s.m) shoots.splice(i, 1);
    }
  }
  addEventListener('pointermove', e => { mx = (e.clientX / W - .5) * 2; my = (e.clientY / H - .5) * 2; }, { passive: true });
  function loop(t) { tx += (mx - tx) * .04; ty += (my - ty) * .04; draw(t); requestAnimationFrame(loop); }
  addEventListener('resize', resize); resize();
  if (!reduce) requestAnimationFrame(loop);
})();
