// Opens the local V5 to a phone on the same Wi-Fi. Run: node phone.mjs, stop: Ctrl+C.
// The site itself keeps answering only this computer. This program passes requests on, without the admin panel.
import http from 'node:http';
import os from 'node:os';

const SITE = { host: '127.0.0.1', port: 3196 };
const PORT = 3198;
const origin = `http://${SITE.host}:${SITE.port}`;

// Home networks only: 192.168.x.x, 10.x.x.x, 172.16-31.x.x. Virtual adapters of Docker, WSL and VPN are skipped.
const address = process.argv[2] ?? Object.entries(os.networkInterfaces())
  .filter(([name]) => !/vethernet|wsl|docker|tailscale|virtual|vmware|vpn/i.test(name))
  .flatMap(([, list]) => list)
  .find((item) => item.family === 'IPv4' && !item.internal && /^(192\.168|10|172\.(1[6-9]|2\d|3[01]))\./.test(item.address))?.address;
if (!address) {
  console.error('Компьютер не подключён к домашней сети.');
  process.exit(1);
}

const isText = (type = '') => /^(text\/|application\/(json|javascript|ld\+json|xml|manifest\+json))/.test(type);

function relay(request, response) {
  const here = `http://${request.headers.host}`;
  const known = [`${address}:${PORT}`, `127.0.0.1:${PORT}`, `localhost:${PORT}`];
  let path = '', target = '';
  try {
    // The site receives exactly the address that was checked here.
    const url = new URL(origin + request.url.replace(/^[/\\]+/, '/'));
    target = url.pathname.replace(/\/{2,}/g, '/') + url.search;
    path = decodeURIComponent(url.pathname).replace(/[/\\]+/g, '/').toLowerCase();
  } catch { /* An unreadable address is refused below. */ }
  if (!path || !known.includes(request.headers.host) || path.startsWith('/admin')) {
    response.writeHead(403, { 'Content-Type': 'text/plain; charset=utf-8' });
    response.end('С телефона этот адрес закрыт.');
    return;
  }
  const headers = { ...request.headers, host: `${SITE.host}:${SITE.port}`, 'accept-encoding': 'identity' };
  for (const name of ['origin', 'referer']) if (headers[name]) headers[name] = headers[name].replace(here, origin);

  const upstream = http.request({ ...SITE, method: request.method, path: target, headers }, (answer) => {
    const back = { ...answer.headers };
    if (back.location) back.location = back.location.replace(origin, here);
    if (!isText(back['content-type']) || request.method === 'HEAD') {
      response.writeHead(answer.statusCode, back);
      answer.pipe(response);
      return;
    }
    // Pages contain full links to the computer's own address: point them at the address the phone uses.
    const parts = [];
    answer.on('data', (part) => parts.push(part));
    answer.on('end', () => {
      const body = Buffer.from(Buffer.concat(parts).toString('utf8')
        .replaceAll(origin, here)
        .replaceAll(origin.replaceAll('/', '\\/'), here.replaceAll('/', '\\/')));
      delete back['transfer-encoding'];
      if (![204, 304].includes(answer.statusCode)) back['content-length'] = body.length;
      response.writeHead(answer.statusCode, back);
      response.end(body);
    });
  });
  upstream.on('error', () => {
    if (response.headersSent) return response.destroy();
    response.writeHead(502, { 'Content-Type': 'text/plain; charset=utf-8' });
    response.end('Сайт на компьютере не запущен.');
  });
  request.on('aborted', () => upstream.destroy());
  request.pipe(upstream);
}

for (const host of new Set([address, '127.0.0.1'])) {
  http.createServer(relay).listen(PORT, host).on('error', (error) => {
    console.error(`${host}:${PORT}: ${error.message}`);
    process.exit(1);
  });
}
console.log(`Откройте на телефоне: http://${address}:${PORT}/`);
