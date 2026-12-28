const http = require('node:http');
const path = require('node:path');
const fs = require('node:fs/promises');

const assets = new Map([
    ['/', ['shade-preview.html', 'text/html; charset=utf-8']],
    ['/shade-preview.html', ['shade-preview.html', 'text/html; charset=utf-8']],
    ['/build/assets/app-BxI8SQqz.css', ['build/assets/app-BxI8SQqz.css', 'text/css; charset=utf-8']],
]);

const server = http.createServer(async (request, response) => {
    const asset = assets.get(request.url.split('?')[0]);
    if (!asset || !['GET', 'HEAD'].includes(request.method)) {
        response.writeHead(404).end();
        return;
    }
    try {
        const content = await fs.readFile(path.join(__dirname, 'public', asset[0]));
        response.writeHead(200, { 'Content-Type': asset[1], 'Cache-Control': 'no-store' });
        response.end(request.method === 'HEAD' ? undefined : content);
    } catch {
        response.writeHead(500).end();
    }
});

server.on('error', error => {
    console.error('Preview startup failed:', error.code);
    process.exitCode = 1;
});
server.listen(8765, '127.0.0.1', () => console.log('Shade ERP preview: http://127.0.0.1:8765/'));
