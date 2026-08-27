import { getStore } from '@netlify/blobs';

const MAX = 30 * 1024 * 1024;

function clean(s, max) {
  if (max === undefined) max = 64;
  s = String(s === null || s === undefined ? '' : s).replace(/[\x00-\x1F<>"'\\]/g, '').trim();
  return s.length > max ? s.slice(0, max) : s;
}

export default async (req) => {
  const store = getStore('arcade');
  const url = new URL(req.url);
  const act = url.searchParams.get('act') || 'list';
  try {
    if (act === 'list') {
      const idx = await store.get('index', { type: 'json' });
      const arr = Array.isArray(idx) ? idx : [];
      arr.sort((x, y) => ((y.ts || 0) - (x.ts || 0)));
      return Response.json({ ok: true, games: arr });
    }

    if (act === 'upload') {
      const id = String(url.searchParams.get('id') || '').replace(/[^a-zA-Z0-9\-]/g, '');
      const chunk = parseInt(url.searchParams.get('chunk') || '', 10);
      const total = parseInt(url.searchParams.get('total') || '', 10);
      if (!id || id.length > 64 || !(chunk >= 0) || !(total >= 1)) {
        return Response.json({ ok: false, error: 'bad params' }, { status: 400 });
      }
      let body = '';
      try { body = await req.text(); } catch (e) { body = ''; }
      let buf = null;
      try {
        const j = JSON.parse(body);
        if (j && typeof j.b64 === 'string') buf = Buffer.from(j.b64, 'base64');
      } catch (e) {}
      if (!buf) return Response.json({ ok: false, error: 'bad body' }, { status: 400 });
      const key = id + '.html';
      let whole = buf;
      if (chunk > 0) {
        const prev = await store.get(key, { type: 'arrayBuffer' });
        if (prev) whole = Buffer.concat([Buffer.from(prev), buf]);
      }
      if (whole.length > MAX) return Response.json({ ok: false, error: 'too large' }, { status: 413 });
      await store.set(key, whole);
      if (chunk < total - 1) return Response.json({ ok: true, progress: chunk + 1 });
      let name = clean(url.searchParams.get('name'), 120);
      if (name && !/\.(html?|xhtml)$/i.test(name)) name += '.html';
      const g = {
        id: id,
        name: name || 'game.html',
        author: clean(url.searchParams.get('author'), 40) || '匿名',
        uid: clean(url.searchParams.get('uid'), 40),
        ts: Date.now(),
        size: whole.length,
        views: 0,
        server: true
      };
      const idx0 = await store.get('index', { type: 'json' });
      const idx = Array.isArray(idx0) ? idx0 : [];
      idx.push(g);
      await store.setJSON('index', idx);
      return Response.json({ ok: true, game: g });
    }

    if (act === 'file') {
      const id = String(url.searchParams.get('id') || '').replace(/[^a-zA-Z0-9\-]/g, '');
      const data = await store.get(id + '.html', { type: 'arrayBuffer' });
      if (!data) return new Response('not found', { status: 404 });
      return new Response(Buffer.from(data), { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
    }

    if (act === 'play') {
      const id = String(url.searchParams.get('id') || '').replace(/[^a-zA-Z0-9\-]/g, '');
      const idx0 = await store.get('index', { type: 'json' });
      const idx = Array.isArray(idx0) ? idx0 : [];
      let v = 0;
      for (const g of idx) {
        if (g.id === id) { v = (+(g.views || 0)) + 1; g.views = v; }
      }
      await store.setJSON('index', idx);
      return Response.json({ ok: true, views: v });
    }

    if (act === 'delete') {
      const id = String(url.searchParams.get('id') || '').replace(/[^a-zA-Z0-9\-]/g, '');
      const uid = clean(url.searchParams.get('uid'), 40);
      const idx0 = await store.get('index', { type: 'json' });
      const idx = Array.isArray(idx0) ? idx0 : [];
      let ok = false, at = -1;
      for (let i = 0; i < idx.length; i++) {
        const g = idx[i];
        if (g.id === id) {
          if (String(g.uid || '') !== uid) break;
          at = i; ok = true; break;
        }
      }
      if (ok) {
        idx.splice(at, 1);
        await store.setJSON('index', idx);
        await store.delete(id + '.html');
      }
      return Response.json({ ok: ok });
    }

    return Response.json({ ok: false, error: 'bad act' }, { status: 400 });
  } catch (err) {
    return Response.json({ ok: false, error: String((err && err.message) || err) }, { status: 500 });
  }
};