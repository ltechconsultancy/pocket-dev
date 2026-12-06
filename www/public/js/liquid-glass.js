/* Liquid glass (Apple-achtig) voor Chromium / WebView2.
 *
 * Techniek (zie o.a. LogRocket, Frontend Masters, kube.io): backdrop-filter kan een
 * SVG-filter gebruiken. Per glaspaneel maken we een "displacement map": een plaatje
 * waarvan rood/groen per pixel zegt hoe ver de achtergrond verschoven wordt. In het
 * midden 0 (helder, vlak glas), aan de rand (de "bezel") buigt het licht naar binnen,
 * zoals bij een afgeronde glazen rand. Daarna blur + verzadiging, en in CSS een
 * spiegelende lichtrand (specular).
 *
 * Firefox/Safari: backdrop-filter met url() werkt daar niet; dan blijft gewoon het
 * blur-glas uit glass.css staan (geen kapotte weergave).
 *
 *   liquidGlass.apply('.shadow-lg, .note', { bezel: 22, scale: 70, blur: 3 })
 *   liquidGlass.clear()
 */
(function () {
  const NS = 'http://www.w3.org/2000/svg';
  let svg, defs, n = 0;
  const applied = new Map(); // element -> filter id

  function host() {
    if (svg) return;
    svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('width', '0'); svg.setAttribute('height', '0');
    svg.style.position = 'absolute';
    defs = document.createElementNS(NS, 'defs');
    svg.appendChild(defs);
    document.body.appendChild(svg);
  }

  // Signed distance tot een afgeronde rechthoek (midden = 0,0). Negatief = binnen.
  function sd(px, py, w, h, r) {
    const qx = Math.abs(px) - (w / 2 - r), qy = Math.abs(py) - (h / 2 - r);
    return Math.hypot(Math.max(qx, 0), Math.max(qy, 0)) + Math.min(Math.max(qx, qy), 0) - r;
  }

  // Displacement map als data-URL. Alleen de rand (bezel) buigt; profiel = convexe lens.
  function map(w, h, r, bezel) {
    const c = document.createElement('canvas');
    c.width = w; c.height = h;
    const ctx = c.getContext('2d');
    const img = ctx.createImageData(w, h);
    const d = img.data;
    for (let y = 0; y < h; y++) {
      for (let x = 0; x < w; x++) {
        const px = x + 0.5 - w / 2, py = y + 0.5 - h / 2;
        const s = sd(px, py, w, h, r);
        const inside = -s;
        let R = 128, G = 128;
        if (inside >= 0 && inside < bezel) {
          const t = 1 - inside / bezel;              // 1 aan de rand, 0 aan de binnenkant van de bezel
          const mag = t * t * (3 - 2 * t);           // smoothstep: zachte overgang naar vlak glas
          const nx = sd(px + 1, py, w, h, r) - sd(px - 1, py, w, h, r);
          const ny = sd(px, py + 1, w, h, r) - sd(px, py - 1, w, h, r);
          const len = Math.hypot(nx, ny) || 1;
          // naar binnen samplen: de rand "vergroot" wat er net binnen ligt
          R = 128 - (nx / len) * mag * 127;
          G = 128 - (ny / len) * mag * 127;
        }
        const i = (y * w + x) * 4;
        d[i] = R; d[i + 1] = G; d[i + 2] = 128; d[i + 3] = 255;
      }
    }
    ctx.putImageData(img, 0, 0);
    return c.toDataURL();
  }

  function filterFor(el, o) {
    const rect = el.getBoundingClientRect();
    const w = Math.max(2, Math.round(rect.width)), h = Math.max(2, Math.round(rect.height));
    const r = Math.min(parseFloat(getComputedStyle(el).borderTopLeftRadius) || 0, w / 2, h / 2);
    const bezel = Math.min(o.bezel, w / 2 - 1, h / 2 - 1);
    const id = 'lg-' + (++n);
    const f = document.createElementNS(NS, 'filter');
    f.setAttribute('id', id);
    f.setAttribute('x', '0'); f.setAttribute('y', '0');
    f.setAttribute('width', w); f.setAttribute('height', h);
    f.setAttribute('filterUnits', 'userSpaceOnUse');
    f.setAttribute('primitiveUnits', 'userSpaceOnUse');
    f.setAttribute('color-interpolation-filters', 'sRGB');
    f.innerHTML = `
      <feGaussianBlur in="SourceGraphic" stdDeviation="${o.blur}" result="blur"/>
      <feImage href="${map(w, h, r, bezel)}" x="0" y="0" width="${w}" height="${h}" preserveAspectRatio="none" result="map"/>
      <feDisplacementMap in="blur" in2="map" scale="${o.scale}" xChannelSelector="R" yChannelSelector="G" result="refract"/>
      <feColorMatrix in="refract" type="saturate" values="${o.saturate}"/>`;
    defs.appendChild(f);
    return id;
  }

  function apply(selector, opts) {
    const o = Object.assign({ bezel: 22, scale: 70, blur: 3, saturate: 1.7 }, opts || {});
    host();
    clear();
    document.querySelectorAll(selector).forEach(el => {
      const id = filterFor(el, o);
      applied.set(el, id);
      el.style.backdropFilter = `url(#${id})`;
      el.style.webkitBackdropFilter = `url(#${id})`;
      el.classList.add('lg-on');
    });
  }

  function clear() {
    applied.forEach((id, el) => {
      el.style.backdropFilter = ''; el.style.webkitBackdropFilter = '';
      el.classList.remove('lg-on');
      const f = defs && defs.querySelector('#' + id); if (f) f.remove();
    });
    applied.clear();
  }

  window.liquidGlass = { apply, clear };
})();
