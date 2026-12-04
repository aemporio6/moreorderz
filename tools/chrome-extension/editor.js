/* MoreOrderz Capture – the picture editor (the same tools as the tool's Capture screen): crop, mark, arrow, circle, box, blur, text, size, turn, undo. */
function moEditImage(src, first) {
  return new Promise(resolve => {
    const img = new Image(); const url = typeof src === 'string' ? src : URL.createObjectURL(src);
    img.onload = () => {
      let cv = document.createElement('canvas'); cv.width = img.naturalWidth; cv.height = img.naturalHeight; cv.getContext('2d').drawImage(img, 0, 0);
      const hist = []; let tool = first || 'pen', color = '#e0242b';
      const T = [['crop', '✂ Crop'], ['pen', '✎ Mark'], ['arrow', '➜'], ['circle', '◯'], ['box', '▭'], ['blur', '▦ Blur'], ['text', 'T']];
      const ov = document.createElement('div'); ov.className = 'ed';
      ov.innerHTML = `<div class="bar">${T.map(([k, l]) => `<button class="btn" data-t="${k}" type="button" title="${k}">${l}</button>`).join('')}
        <input type="color" value="${color}" data-col style="width:34px;height:32px;padding:2px">
        <select data-size style="width:auto;padding:4px"><option value="1">100 %</option><option value=".75">75 %</option><option value=".5">50 %</option></select>
        <button class="btn" data-rot type="button" title="Turn">⟳</button><button class="btn" data-undo type="button">↶</button>
        <span style="flex:1"></span><button class="btn" data-no type="button">Cancel</button><button class="btn primary" data-ok type="button">Use it</button></div>
        <div class="wrap"><canvas></canvas></div><div class="hint">Drag on the picture. Crop keeps what you draw · Blur hides a name, number or face.</div>`;
      document.body.appendChild(ov);
      const view = ov.querySelector('canvas'), vx = view.getContext('2d');
      const draw = () => { view.width = cv.width; view.height = cv.height; vx.drawImage(cv, 0, 0); };
      const copy = () => { const c2 = document.createElement('canvas'); c2.width = cv.width; c2.height = cv.height; c2.getContext('2d').drawImage(cv, 0, 0); return c2; };
      const push = () => { hist.push(cv); if (hist.length > 25) hist.shift(); cv = copy(); };
      const pick = k => { tool = k; ov.querySelectorAll('[data-t]').forEach(b => b.classList.toggle('on', b.dataset.t === k)); };
      ov.querySelectorAll('[data-t]').forEach(b => b.onclick = () => pick(b.dataset.t)); pick(tool);
      ov.querySelector('[data-col]').oninput = e => { color = e.target.value; };
      const pt = e => { const r = view.getBoundingClientRect(); return [(e.clientX - r.left) * cv.width / r.width, (e.clientY - r.top) * cv.height / r.height]; };
      const lw = () => Math.max(3, Math.round(Math.max(cv.width, cv.height) / 250));
      const shape = (x, a, b, final) => { x.save(); x.strokeStyle = color; x.fillStyle = color; x.lineWidth = lw(); x.lineCap = 'round';
        const [x0, y0] = a, [x1, y1] = b, w = x1 - x0, h = y1 - y0;
        if (tool === 'arrow') { x.beginPath(); x.moveTo(x0, y0); x.lineTo(x1, y1); x.stroke(); const an = Math.atan2(h, w), L = lw() * 5; x.beginPath(); x.moveTo(x1, y1); x.lineTo(x1 - L * Math.cos(an - .45), y1 - L * Math.sin(an - .45)); x.lineTo(x1 - L * Math.cos(an + .45), y1 - L * Math.sin(an + .45)); x.closePath(); x.fill(); }
        else if (tool === 'circle') { x.beginPath(); x.ellipse(x0 + w / 2, y0 + h / 2, Math.abs(w / 2), Math.abs(h / 2), 0, 0, Math.PI * 2); x.stroke(); }
        else if (tool === 'box') x.strokeRect(x0, y0, w, h);
        else if (!final) { x.setLineDash([lw() * 2, lw() * 2]); x.strokeStyle = tool === 'crop' ? '#1f9d6a' : '#555'; x.strokeRect(x0, y0, w, h); }
        x.restore(); };
      let a = null, last = null;
      view.addEventListener('pointerdown', e => { e.preventDefault(); view.setPointerCapture(e.pointerId); a = pt(e); last = a;
        if (tool === 'text') { const p = a; a = null; let done = 0; const box = document.createElement('input'); box.placeholder = 'Write, then Enter'; box.style.cssText = `position:fixed;left:${Math.min(e.clientX, innerWidth - 200)}px;top:${e.clientY}px;z-index:60;width:190px`; ov.appendChild(box); setTimeout(() => box.focus(), 0);
          const fin = () => { if (done++) return; const v = box.value.trim(); box.remove(); if (!v) return; push(); const x = cv.getContext('2d'); x.fillStyle = color; x.font = `bold ${lw() * 6}px sans-serif`; x.fillText(v, p[0], p[1]); draw(); };
          box.onkeydown = k => { if (k.key === 'Enter') fin(); if (k.key === 'Escape') { done = 1; box.remove(); } }; box.onblur = fin; return; }
        if (tool === 'pen') push(); });
      view.addEventListener('pointermove', e => { if (!a) return; const b = pt(e);
        if (tool === 'pen') { const x = cv.getContext('2d'); x.strokeStyle = color; x.lineWidth = lw(); x.lineCap = 'round'; x.beginPath(); x.moveTo(last[0], last[1]); x.lineTo(b[0], b[1]); x.stroke(); last = b; draw(); return; }
        draw(); shape(vx, a, b, false); });
      view.addEventListener('pointerup', e => { if (!a) return; const b = pt(e), s0 = a; a = null; if (tool === 'pen') return;
        const x0 = Math.max(0, Math.min(s0[0], b[0])), y0 = Math.max(0, Math.min(s0[1], b[1])), w = Math.min(cv.width, Math.max(s0[0], b[0])) - x0, h = Math.min(cv.height, Math.max(s0[1], b[1])) - y0;
        if (w < 6 || h < 6) { draw(); return; }
        if (tool === 'crop') { hist.push(cv); const c2 = document.createElement('canvas'); c2.width = Math.round(w); c2.height = Math.round(h); c2.getContext('2d').drawImage(cv, x0, y0, w, h, 0, 0, w, h); cv = c2; if (first === 'crop') pick('pen'); }
        else if (tool === 'blur') { push(); const x = cv.getContext('2d'), k = Math.max(6, Math.round(Math.min(w, h) / 6)); const sm = document.createElement('canvas'); sm.width = Math.max(1, Math.round(w / k)); sm.height = Math.max(1, Math.round(h / k)); sm.getContext('2d').drawImage(cv, x0, y0, w, h, 0, 0, sm.width, sm.height); x.imageSmoothingEnabled = false; x.drawImage(sm, 0, 0, sm.width, sm.height, x0, y0, w, h); }
        else { push(); shape(cv.getContext('2d'), s0, b, true); }
        draw(); });
      ov.querySelector('[data-undo]').onclick = () => { if (hist.length) { cv = hist.pop(); draw(); } };
      ov.querySelector('[data-rot]').onclick = () => { hist.push(cv); const c2 = document.createElement('canvas'); c2.width = cv.height; c2.height = cv.width; const x = c2.getContext('2d'); x.translate(c2.width, 0); x.rotate(Math.PI / 2); x.drawImage(cv, 0, 0); cv = c2; draw(); };
      const end = r => { ov.remove(); if (typeof src !== 'string') URL.revokeObjectURL(url); resolve(r); };
      ov.querySelector('[data-no]').onclick = () => end(null);
      ov.querySelector('[data-ok]').onclick = () => { const k = +ov.querySelector('[data-size]').value || 1; let out = cv; if (k < 1) { out = document.createElement('canvas'); out.width = Math.round(cv.width * k); out.height = Math.round(cv.height * k); out.getContext('2d').drawImage(cv, 0, 0, out.width, out.height); }
        out.toBlob(b => end(b), 'image/jpeg', .9); };
      draw();
    };
    img.onerror = () => resolve(null);
    img.src = url;
  });
}
