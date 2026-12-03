(() => {
  const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ---------- Fecha y hora en el HUD ---------- */
  const today = document.getElementById('today');
  document.getElementById('year').textContent = new Date().getFullYear();
  const fmtDay = new Intl.DateTimeFormat('es-AR', { weekday: 'long', day: 'numeric', month: 'long' });
  const fmtHour = new Intl.DateTimeFormat('es-AR', { hour: '2-digit', minute: '2-digit' });
  const tick = () => { const d = new Date(); today.textContent = `Hoy · ${fmtDay.format(d)} · ${fmtHour.format(d)}`; };
  tick(); setInterval(tick, 30000);

  /* ---------- Formulario de registro ---------- */
  if (document.getElementById('signup')) {
  const $ = id => document.getElementById(id);
  const form = $('signup'), name = $('name'), user = $('user'), pass = $('pass'), pass2 = $('pass2'),
        code = $('code'), caps = $('caps'), submit = $('submit'), meter = $('meter'),
        meterLabel = $('meterLabel'), match = $('match'), count = $('count'), userMsg = $('userMsg'), formError = $('formError');
  const box = el => el.closest('.control');
  const mark = (el, state) => { box(el).classList.toggle('is-ok', state === true); box(el).classList.toggle('is-bad', state === false); };

  // Mostrar / ocultar contraseñas
  document.querySelectorAll('.eye').forEach(btn => btn.addEventListener('click', () => {
    const input = btn.parentElement.querySelector('input');
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    btn.setAttribute('aria-pressed', String(show));
    btn.setAttribute('aria-label', show ? 'Ocultar contraseña' : 'Mostrar contraseña');
    btn.classList.toggle('showing', show);
    input.focus();
  }));

  // Bloq Mayús
  const checkCaps = e => { if (e.getModifierState) caps.hidden = !e.getModifierState('CapsLock'); };
  [pass, pass2].forEach(i => { i.addEventListener('keydown', checkCaps); i.addEventListener('keyup', checkCaps); i.addEventListener('blur', () => { caps.hidden = true; }); });

  // Usuario
  const userOk = () => /^[a-z][a-z0-9._-]{2,31}$/.test(user.value);
  user.addEventListener('input', () => { user.value = user.value.toLowerCase().replace(/\s+/g, ''); if (user.value) mark(user, userOk()); else mark(user, null); userMsg.textContent = ''; });
  user.addEventListener('blur', () => { if (user.value && !userOk()) userMsg.textContent = 'Usá de 3 a 32 caracteres: empezá con una letra y usá minúsculas, números, punto, guion o guion bajo.'; });

  // Fuerza de la contraseña
  const passwordBytes = v => new TextEncoder().encode(v).length;
  const passwordLength = v => Array.from(v).length;
  const passwordValid = v => passwordLength(v) >= 15 && passwordLength(v) <= 128 && passwordBytes(v) <= 512 && !/[\u0000\r\n]/.test(v);
  const labels = ['Usá 15 caracteres o más', 'Débil', 'Aceptable', 'Buena', 'Excelente'];
  function strength(v) {
    if (!passwordValid(v)) return v.length ? 1 : 0;
    let s = 1;
    if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
    if (/\d/.test(v)) s++;
    if (/[^A-Za-z0-9]/.test(v)) s++;
    if (passwordLength(v) >= 16 && s < 4) s++;
    return Math.min(s, 4);
  }
  function updatePass() {
    const lv = strength(pass.value);
    meter.dataset.level = lv;
    const length = passwordLength(pass.value);
    meterLabel.textContent = pass.value && length < 15
      ? `Faltan ${15 - length} caracteres`
      : !passwordValid(pass.value) && pass.value
        ? 'Usá entre 15 y 128 caracteres válidos'
        : labels[lv];
    if (pass.value) mark(pass, passwordValid(pass.value)); else mark(pass, null);
    updateMatch();
  }
  function updateMatch() {
    if (!pass2.value) { match.textContent = ''; match.className = 'match'; mark(pass2, null); return; }
    const ok = pass2.value === pass.value;
    match.textContent = ok ? '✓ Coinciden' : 'No coinciden';
    match.className = 'match ' + (ok ? 'ok' : 'bad');
    mark(pass2, ok);
  }
  pass.addEventListener('input', updatePass);
  pass2.addEventListener('input', updateMatch);

  // Código de invitación
  function updateCode() {
    const clean = code.value.replace(/\s+/g, '');
    if (clean !== code.value) code.value = clean;
    const n = code.value.length;
    count.textContent = `${n} / 64`;
    count.classList.toggle('ok', n === 64);
    if (n) mark(code, /^[A-Fa-f0-9]{64}$/.test(code.value)); else mark(code, null);
  }
  code.addEventListener('input', updateCode);
  $('paste').addEventListener('click', async () => {
    try { code.value = (await navigator.clipboard.readText()).trim().slice(0, 64); updateCode(); code.focus(); }
    catch { code.focus(); }
  });

  // Envío
  form.addEventListener('submit', e => {
    const errs = [];
    if (!name.value.trim()) errs.push([name, 'Ingresá tu nombre.']);
    if (!userOk()) errs.push([user, 'Elegí un usuario válido.']);
    if (!passwordValid(pass.value)) errs.push([pass, 'La contraseña debe tener entre 15 y 128 caracteres válidos.']);
    else if (pass2.value !== pass.value) errs.push([pass2, 'Las contraseñas no coinciden.']);
    if (!/^[A-Fa-f0-9]{64}$/.test(code.value)) errs.push([code, 'El código de invitación debe tener 64 caracteres hexadecimales.']);
    if (errs.length) {
      e.preventDefault();
      errs.forEach(([el]) => mark(el, false));
      formError.textContent = errs[0][1];
      formError.hidden = false;
      errs[0][0].focus();
      return;
    }
    const legalTerms = $('legalTerms'), legalPrivacy = $('legalPrivacy');
    if (legalTerms && legalPrivacy && (!legalTerms.checked || !legalPrivacy.checked)) {
      e.preventDefault();
      formError.textContent = 'Confirmá los términos y la lectura de privacidad.';
      formError.hidden = false;
      (!legalTerms.checked ? legalTerms : legalPrivacy).focus();
      return;
    }
    formError.hidden = true;
    submit.classList.add('loading');
    submit.setAttribute('aria-busy', 'true');
  });
  form.addEventListener('input', () => { formError.hidden = true; });
  }

  /* ---------- Cielo estrellado ---------- */
  const cv = document.getElementById('sky');
  const ctx = cv.getContext('2d');
  const wrap = document.getElementById('wrap');
  const scene = document.getElementById('scene');
  const tints = ['255,255,255', '205,212,255', '190,178,255', '170,240,228'];
  let W = 0, H = 0, stars = [], shoots = [];
  let mx = 0, my = 0, tx = 0, ty = 0, lastShot = 0, nextShot = 1200;

  function fit() {
    const r = wrap.getBoundingClientRect();
    const s = Math.max(0.42, Math.min(r.width / 880, r.height / 880, 1.15));
    scene.style.setProperty('--s', s.toFixed(3));
    if (typeof sizePlanets === 'function' && planets.length) sizePlanets();
  }

  function resize() {
    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    W = innerWidth; H = innerHeight;
    cv.width = W * dpr; cv.height = H * dpr;
    cv.style.width = W + 'px'; cv.style.height = H + 'px';
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    const n = Math.min(900, Math.round(W * H / 2300));
    stars = Array.from({ length: n }, () => {
      const z = Math.random();
      return {
        x: Math.random() * W, y: Math.random() * H, z,
        r: z * z * 1.5 + 0.25,
        tw: Math.random() * Math.PI * 2,
        sp: 0.6 + Math.random() * 1.8,
        c: tints[Math.random() < 0.72 ? 0 : 1 + Math.floor(Math.random() * 3)]
      };
    });
    fit();
    if (reduce) { drawSky(0); placeMoons(0); drawPlanets(0); }
  }

  function spawnShot() {
    shoots.push({
      x: W * (0.4 + Math.random() * 0.6), y: -20 + Math.random() * H * 0.35,
      vx: -(7 + Math.random() * 5), vy: 3 + Math.random() * 2.5,
      life: 0, max: 55 + Math.random() * 40
    });
  }

  function drawSky(t) {
    ctx.clearRect(0, 0, W, H);
    for (const s of stars) {
      const a = reduce ? 0.8 : 0.35 + 0.65 * Math.sin(s.tw + t * 0.001 * s.sp) ** 2;
      const px = ((s.x + tx * s.z * 18) % W + W) % W;
      const py = ((s.y + ty * s.z * 18) % H + H) % H;
      ctx.fillStyle = `rgba(${s.c},${(a * (0.35 + 0.65 * s.z)).toFixed(3)})`;
      ctx.beginPath(); ctx.arc(px, py, s.r, 0, 6.283); ctx.fill();
      if (s.r > 1.35) {
        ctx.fillStyle = `rgba(${s.c},${(a * 0.1).toFixed(3)})`;
        ctx.beginPath(); ctx.arc(px, py, s.r * 4, 0, 6.283); ctx.fill();
      }
    }
    if (reduce) return;
    if (t - lastShot > nextShot) { spawnShot(); lastShot = t; nextShot = 2600 + Math.random() * 4800; }
    for (let i = shoots.length - 1; i >= 0; i--) {
      const s = shoots[i];
      s.x += s.vx; s.y += s.vy; s.life++;
      const p = s.life / s.max;
      const alpha = p < 0.2 ? p / 0.2 : 1 - (p - 0.2) / 0.8;
      const ex = s.x - s.vx * 14, ey = s.y - s.vy * 14;
      const g = ctx.createLinearGradient(s.x, s.y, ex, ey);
      g.addColorStop(0, `rgba(255,255,255,${alpha.toFixed(3)})`);
      g.addColorStop(1, 'rgba(160,150,255,0)');
      ctx.strokeStyle = g; ctx.lineWidth = 1.6; ctx.lineCap = 'round';
      ctx.beginPath(); ctx.moveTo(s.x, s.y); ctx.lineTo(ex, ey); ctx.stroke();
      if (s.life >= s.max) shoots.splice(i, 1);
    }
  }

  /* ---------- Planetas realistas (WebGL) ---------- */
  const FRAG = `
precision highp float;
uniform vec2 uRes; uniform float uTime, uR, uRing, uType, uTilt, uIncl, uSeed, uSpin, uBands, uWarp;
uniform vec3 uC1, uC2, uC3, uC4, uAtmo, uL;
float hash(vec3 p){ p=fract(p*0.3183099+.1); p*=17.0; return fract(p.x*p.y*p.z*(p.x+p.y+p.z)); }
float noise(vec3 x){ vec3 i=floor(x), f=fract(x); f=f*f*(3.0-2.0*f);
  return mix(mix(mix(hash(i),hash(i+vec3(1,0,0)),f.x),mix(hash(i+vec3(0,1,0)),hash(i+vec3(1,1,0)),f.x),f.y),
             mix(mix(hash(i+vec3(0,0,1)),hash(i+vec3(1,0,1)),f.x),mix(hash(i+vec3(0,1,1)),hash(i+vec3(1,1,1)),f.x),f.y),f.z); }
float fbm(vec3 p){ float a=.5,s=0.; for(int i=0;i<6;i++){ s+=a*noise(p); p=p*2.03+vec3(1.7,9.2,3.1); a*=.5; } return s; }
float h1(float n){ return fract(sin(n)*43758.5453); }
float n1(float x){ float i=floor(x), f=fract(x); f=f*f*(3.-2.*f); return mix(h1(i),h1(i+1.),f); }
mat3 rX(float a){ float c=cos(a),s=sin(a); return mat3(1.,0.,0., 0.,c,s, 0.,-s,c); }
mat3 rY(float a){ float c=cos(a),s=sin(a); return mat3(c,0.,-s, 0.,1.,0., s,0.,c); }
mat3 rZ(float a){ float c=cos(a),s=sin(a); return mat3(c,s,0., -s,c,0., 0.,0.,1.); }

const float RI = 1.24, RO = 2.25;
float ringDens(float r){
  float x = (r-RI)/(RO-RI);
  if(x<0.0||x>1.0) return 0.0;
  float C = smoothstep(0.0,0.06,x)*0.28;
  float B = smoothstep(0.16,0.21,x)*(1.0-smoothstep(0.57,0.60,x));
  float A = smoothstep(0.665,0.69,x)*(1.0-smoothstep(0.95,1.0,x))*0.72;
  float gap = 1.0-0.85*smoothstep(0.855,0.862,x)*(1.0-smoothstep(0.872,0.879,x));
  float fine = 0.72 + 0.3*n1(r*95.0+uSeed) + 0.22*(n1(r*420.0)-0.5) + 0.12*sin(x*160.0);
  return clamp(max(C,max(B,A))*gap*fine,0.0,1.0);
}
vec3 ringCol(float r){
  float x=(r-RI)/(RO-RI);
  vec3 a=vec3(0.84,0.80,0.92), b=vec3(0.70,0.62,0.66), c=vec3(0.55,0.52,0.78);
  vec3 col=mix(a,b,n1(r*28.0+3.0));
  col=mix(col,c,smoothstep(0.6,0.0,x)*0.6);
  return col;
}
vec3 surface(vec3 q){
  float lat=q.y;
  vec3 p=q*2.0+uSeed;
  if(uType>1.5){ // rocoso
    float m=fbm(p*2.2);
    float r=1.0-abs(fbm(p*5.0)*2.0-1.0);
    vec3 col=mix(uC1,uC2,smoothstep(0.3,0.75,m));
    col=mix(col,uC3,pow(r,6.0)*0.5);
    col*=0.8+0.35*fbm(p*14.0);
    col=mix(col,uC4,smoothstep(0.82,0.95,abs(lat))*0.8);
    return col;
  }
  float warp=fbm(p*1.3+vec3(0.,0.,uTime*0.004));
  float w2=fbm(vec3(q.x*4.0,q.y*13.0,q.z*4.0)+warp*1.6+uSeed);
  float b=lat*uBands+(warp-0.5)*uWarp*0.85+(w2-0.5)*uWarp*0.3;
  float t1=n1(b*1.1+uSeed)*0.55+n1(b*2.9+7.0)*0.3+n1(b*8.3+2.0)*0.15;
  float t2=n1(b*4.6+11.0);
  vec3 col=mix(uC1,uC2,smoothstep(0.22,0.78,t1));
  col=mix(col,uC3,smoothstep(0.62,0.95,t2)*smoothstep(0.35,0.7,t1)*0.55);
  col*=0.9+0.1*sin(b*19.0+w2*4.0);
  col*=0.94+0.12*fbm(vec3(q.x*9.0,q.y*40.0,q.z*9.0)+w2*2.0);
  col=mix(col,uC4,smoothstep(0.66,0.9,fbm(p*4.0+w2))*0.14);
  if(uType<0.5){ // tormenta ovalada
    vec3 sd=normalize(vec3(0.55,-0.32,0.77));
    vec3 dv=q-sd; float d=length(dv*vec3(0.7,1.9,0.7));
    float sw=fbm(q*14.0+d*8.0);
    col=mix(col,mix(uC3,vec3(0.95,0.78,0.88),0.5)*(0.85+0.3*sw),smoothstep(0.17,0.04,d)*0.85);
    col=mix(col,uC1*0.9,smoothstep(0.19,0.17,d)*smoothstep(0.15,0.17,d)*0.5);
  }
  col*=mix(1.0,0.62,smoothstep(0.7,1.0,abs(lat)));
  return col;
}
void main(){
  float m=min(uRes.x,uRes.y);
  vec2 uv=(gl_FragCoord.xy*2.0-uRes)/m;
  float px=2.0/m, R=uR, d=length(uv);
  mat3 M=rZ(uTilt)*rX(uIncl);
  mat3 Mi=rX(-uIncl)*rZ(-uTilt);
  vec3 N=M*vec3(0.,1.,0.);
  vec3 L=normalize(uL);
  vec4 ring=vec4(0.); float tR=-1e9;
  if(uRing>0.5){
    float t=-(N.x*uv.x+N.y*uv.y)/N.z;
    vec3 h=vec3(uv,t);
    float rr=length(h)/R;
    float dn=ringDens(rr);
    if(dn>0.0){
      float b=dot(h,L), c=dot(h,h)-R*R, disc=b*b-c;
      float sh=1.0;
      if(-b>0.0) sh=1.0-0.9*smoothstep(-R*R*0.015,R*R*0.015,disc);
      float nl=abs(dot(N,L));
      vec3 rc=ringCol(rr)*(0.25+0.95*nl)*sh;
      rc+=vec3(0.35,0.3,0.55)*0.08*(1.0-dn);
      ring=vec4(rc,dn*0.92); tR=t;
    }
  }
  vec3 pc=vec3(0.); float pa=0.; float zs=-1e9;
  if(d<R+px){
    float z=sqrt(max(R*R-d*d,0.));
    vec3 p=vec3(uv,z), n=p/R;
    vec3 q=rY(uTime*uSpin)*(Mi*n);
    vec3 base=surface(q);
    float ndl=dot(n,L);
    float diff=smoothstep(-0.12,1.0,ndl);
    diff=diff*diff*(3.0-2.0*diff)*0.75+max(ndl,0.0)*0.35;
    float rs=1.0;
    if(uRing>0.5){
      float dl=dot(N,L);
      if(abs(dl)>1e-3){ float tt=-dot(N,p)/dl; if(tt>0.0){ vec3 hh=p+L*tt; rs=1.0-0.82*ringDens(length(hh)/R); } }
    }
    vec3 col=base*diff*rs*1.12*mix(0.72,1.0,pow(n.z,0.45));
    float term=smoothstep(0.25,0.0,abs(ndl))*step(-0.05,ndl);
    col+=vec3(0.9,0.45,0.55)*term*0.06*rs;
    float fres=pow(1.0-n.z,2.6);
    col+=uAtmo*fres*(0.08+0.95*smoothstep(-0.3,0.8,ndl));
    col+=base*0.012;
    float spec=pow(max(dot(reflect(-L,n),vec3(0.,0.,1.)),0.0),24.0)*0.07;
    col+=vec3(spec);
    pc=col; pa=clamp((R-d)/px+0.5,0.,1.); zs=z;
  }
  float halo=0.0;
  if(d>R*0.97){
    float x=max(d-R,0.0)/R;
    float lit=clamp(dot(uv/d,normalize(L.xy))*0.55+0.5,0.0,1.0);
    halo=exp(-x*22.0)*(0.15+0.85*lit)*0.75;
  }
  vec3 col=uAtmo*halo; float a=halo*0.9;
  if(ring.a>0.0 && tR<zs){ col=ring.rgb*ring.a+col*(1.0-ring.a); a=ring.a+a*(1.0-ring.a); }
  col=pc*pa+col*(1.0-pa); a=pa+a*(1.0-pa);
  if(ring.a>0.0 && tR>=zs){ col=ring.rgb*ring.a+col*(1.0-ring.a); a=ring.a+a*(1.0-ring.a); }
  gl_FragColor=vec4(col,clamp(a,0.0,1.0));
}`;
  const VERT = 'attribute vec2 p;void main(){gl_Position=vec4(p,0.,1.);}';
  const hex = h => [1,3,5].map(i => parseInt(h.slice(i,i+2),16)/255);

  function makePlanet(canvas, o) {
    const gl = canvas.getContext('webgl', { premultipliedAlpha: true, alpha: true, antialias: false });
    if (!gl) return null;
    const sh = (t, src) => { const s = gl.createShader(t); gl.shaderSource(s, src); gl.compileShader(s);
      if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) throw new Error(gl.getShaderInfoLog(s)); return s; };
    const pr = gl.createProgram();
    gl.attachShader(pr, sh(gl.VERTEX_SHADER, VERT));
    gl.attachShader(pr, sh(gl.FRAGMENT_SHADER, FRAG));
    gl.linkProgram(pr); gl.useProgram(pr);
    const buf = gl.createBuffer(); gl.bindBuffer(gl.ARRAY_BUFFER, buf);
    gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1,-1, 3,-1, -1,3]), gl.STATIC_DRAW);
    const loc = gl.getAttribLocation(pr, 'p'); gl.enableVertexAttribArray(loc);
    gl.vertexAttribPointer(loc, 2, gl.FLOAT, false, 0, 0);
    const U = n => gl.getUniformLocation(pr, n);
    const f = { uR:o.R, uRing:o.ring?1:0, uType:o.type, uTilt:o.tilt*Math.PI/180, uIncl:o.incl*Math.PI/180,
                uSeed:o.seed, uSpin:o.spin, uBands:o.bands, uWarp:o.warp };
    for (const k in f) gl.uniform1f(U(k), f[k]);
    for (const k of ['uC1','uC2','uC3','uC4','uAtmo']) gl.uniform3fv(U(k), hex(o[k]));
    gl.uniform3fv(U('uL'), [-0.58, 0.48, 0.66]);
    const uRes = U('uRes'), uTime = U('uTime');
    let w = 0, h = 0;
    return {
      size(scale) {
        const dpr = Math.min(window.devicePixelRatio || 1, 2);
        const css = canvas.offsetWidth * scale;
        const px = Math.max(2, Math.min(o.max || 1600, Math.round(css * dpr)));
        if (px !== w) { w = h = px; canvas.width = px; canvas.height = px; gl.viewport(0, 0, px, px); gl.uniform2f(uRes, px, px); }
      },
      draw(t) { gl.uniform1f(uTime, t); gl.drawArrays(gl.TRIANGLES, 0, 3); }
    };
  }

  let planets = [];
  try {
    planets = [
      makePlanet(document.getElementById('pTeal'), { R:.62, ring:false, type:1, tilt:-20, incl:10, seed:11.2, spin:.05, bands:2.4, warp:.22,
        uC1:'#0f4f5a', uC2:'#3fa9a8', uC3:'#bff3ea', uC4:'#7dd3fc', uAtmo:'#5eead4', max:300 }),
      makePlanet(document.getElementById('pPink'), { R:.55, ring:false, type:2, tilt:10, incl:5, seed:27.4, spin:.06, bands:0, warp:0,
        uC1:'#5a1f3d', uC2:'#c96a8e', uC3:'#ffd6e6', uC4:'#f6e9f0', uAtmo:'#f472b6', max:200 })
    ];
    if (planets.some(p => !p)) throw new Error('sin WebGL');
  } catch (e) {
    planets = [];
    document.body.classList.add('no-gl');
  }
  const sizePlanets = () => { const s = parseFloat(getComputedStyle(scene).getPropertyValue('--s')) || 1; planets.forEach(p => p.size(s)); };
  const drawPlanets = t => planets.forEach(p => p.draw(t / 1000));

  /* ---------- Lunas en órbita ---------- */
  const TILT = -14 * Math.PI / 180, C = 380, ct = Math.cos(TILT), st = Math.sin(TILT);
  const moons = [...document.querySelectorAll('.moon')].map(el => ({
    el, rx: +el.dataset.rx, ry: +el.dataset.ry, sp: +el.dataset.speed, ph: +el.dataset.phase * Math.PI / 180
  }));
  function placeMoons(t) {
    for (const m of moons) {
      const a = m.ph + t * 0.001 * m.sp;
      const lx = m.rx * Math.cos(a), ly = m.ry * Math.sin(a);
      const X = C + lx * ct - ly * st, Y = C + lx * st + ly * ct;
      const depth = (Math.sin(a) + 1) / 2;            // 0 = atrás, 1 = adelante
      const front = Math.sin(a) > 0;
      m.el.style.transform = `translate(${X.toFixed(1)}px,${Y.toFixed(1)}px) scale(${(0.8 + 0.2 * depth).toFixed(3)})`;
      m.el.style.zIndex = front ? 6 : 2;
      m.el.style.opacity = (0.55 + 0.45 * depth).toFixed(2);
    }
  }

  /* ---------- Parallax con el mouse ---------- */
  addEventListener('pointermove', e => {
    mx = (e.clientX / W - 0.5) * 2;
    my = (e.clientY / H - 0.5) * 2;
  }, { passive: true });

  function loop(t) {
    tx += (mx - tx) * 0.04; ty += (my - ty) * 0.04;
    drawSky(t);
    placeMoons(t);
    drawPlanets(t);
    wrap.style.transform = `translate3d(${(-tx * 12).toFixed(2)}px,${(-ty * 9).toFixed(2)}px,0)`;
    requestAnimationFrame(loop);
  }

  addEventListener('resize', resize);
  resize();
  if (!reduce) requestAnimationFrame(loop);
})();
