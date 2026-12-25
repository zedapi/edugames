// Static origin for browser measurement specs: serves `public/` with `Range`,
// validators, the browser TTL deploy/nginx/cache.conf gives each prefix and the
// compression deploy/nginx/gzip.conf gives each type, and proxies everything else
// to the application server. `php artisan serve` answers a range request with 200
// and the whole body and compresses nothing, so byte counts taken through it are
// inflated and its cache behaviour is unobservable.
import http from 'node:http';
import path from 'node:path';
import { createGzip } from 'node:zlib';
import { createReadStream } from 'node:fs';
import { stat } from 'node:fs/promises';
import { fileURLToPath, pathToFileURL } from 'node:url';

const PUBLIC_ROOT = path.resolve(fileURLToPath(new URL('../../../public/', import.meta.url)));
const PORT = Number(process.env.RANGE_ORIGIN_PORT || process.argv[2] || 8126);
const UPSTREAM = new URL(process.env.RANGE_ORIGIN_UPSTREAM || 'http://127.0.0.1:8124');

const CONTENT_TYPES = {
    '.mp4': 'video/mp4',
    '.mp3': 'audio/mpeg',
    '.webm': 'video/webm',
    '.wav': 'audio/wav',
    '.webp': 'image/webp',
    '.png': 'image/png',
    '.jpg': 'image/jpeg',
    '.jpeg': 'image/jpeg',
    '.gif': 'image/gif',
    '.svg': 'image/svg+xml',
    '.ico': 'image/x-icon',
    '.woff2': 'font/woff2',
    '.woff': 'font/woff',
    '.ttf': 'font/ttf',
    '.js': 'text/javascript; charset=utf-8',
    '.css': 'text/css; charset=utf-8',
    '.json': 'application/json; charset=utf-8',
    '.map': 'application/json; charset=utf-8',
    '.txt': 'text/plain; charset=utf-8',
    '.xml': 'application/xml; charset=utf-8',
    '.webmanifest': 'application/manifest+json; charset=utf-8',
};

const HOP_BY_HOP = [
    'connection',
    'keep-alive',
    'proxy-authenticate',
    'proxy-authorization',
    'te',
    'trailer',
    'transfer-encoding',
    'upgrade',
];

// deploy/nginx/gzip.conf: `gzip_comp_level 5`, `gzip_min_length 1024`,
// `gzip_vary on`, and its `gzip_types` list verbatim, plus the `text/html` that
// file leaves implicit under `gzip on`. The media, `woff2` and raster types this
// origin also serves are absent there and so stay uncompressed.
const GZIP_LEVEL = 5;
const GZIP_MIN_LENGTH = 1024;
const GZIP_TYPES = new Set([
    'text/html',
    'text/plain',
    'text/css',
    'text/xml',
    'text/javascript',
    'application/json',
    'application/javascript',
    'application/xml',
    'application/xml+rss',
    'image/svg+xml',
    'application/manifest+json',
    'font/ttf',
    'application/vnd.ms-fontobject',
]);

// cache.conf:32 for content-hashed build output, cache.conf:44 for the unhashed
// media this game ships; `s-maxage` is an edge directive no browser reads, so
// only the browser TTL is mirrored here.
const HASHED_MEDIA = /^\/assets\/.+\.[0-9a-f]{8}\.(?:mp3|mp4|ogg|webm|wav|webp)$/i;

function cacheControlFor(pathname) {
    return pathname.startsWith('/build/') || HASHED_MEDIA.test(pathname)
        ? 'public, max-age=31536000, immutable'
        : 'public, max-age=86400';
}

function resolvePublicFile(pathname) {
    let decoded;

    try {
        decoded = decodeURIComponent(pathname);
    } catch (_) {
        return null;
    }

    if (decoded.includes('\0')) return null;

    const extension = path.extname(decoded).toLowerCase();
    if (!Object.prototype.hasOwnProperty.call(CONTENT_TYPES, extension)) return null;

    // `path.resolve` collapses `..`, so the prefix test below is what keeps a
    // crafted path inside `public/`.
    const target = path.resolve(PUBLIC_ROOT, decoded.replace(/^[/\\]+/, ''));
    if (!target.startsWith(PUBLIC_ROOT + path.sep)) return null;

    return { target, contentType: CONTENT_TYPES[extension] };
}

function parseRange(header, size) {
    const match = /^bytes=(\d*)-(\d*)$/.exec(String(header).trim());
    if (!match) return { kind: 'ignore' };

    const [, rawStart, rawEnd] = match;
    if (rawStart === '' && rawEnd === '') return { kind: 'unsatisfiable' };

    if (rawStart === '') {
        const suffix = Number(rawEnd);
        if (!suffix || size === 0) return { kind: 'unsatisfiable' };

        return { kind: 'partial', start: Math.max(size - suffix, 0), end: size - 1 };
    }

    const start = Number(rawStart);
    if (start >= size) return { kind: 'unsatisfiable' };

    const end = rawEnd === '' ? size - 1 : Math.min(Number(rawEnd), size - 1);
    if (end < start) return { kind: 'unsatisfiable' };

    return { kind: 'partial', start, end };
}

function isNotModified(req, etag, mtimeMs) {
    const ifNoneMatch = req.headers['if-none-match'];

    if (ifNoneMatch) {
        return ifNoneMatch
            .split(',')
            .map((tag) => tag.trim())
            .some((tag) => tag === '*' || tag === etag || tag === `W/${etag}`);
    }

    const ifModifiedSince = Date.parse(req.headers['if-modified-since'] || '');

    return Number.isFinite(ifModifiedSince) && Math.floor(mtimeMs / 1000) * 1000 <= ifModifiedSince;
}

function baseType(value) {
    return String(value || '').split(';')[0].trim().toLowerCase();
}

function acceptsGzip(req) {
    return String(req.headers['accept-encoding'] || '').toLowerCase().includes('gzip');
}

function withAcceptEncoding(vary) {
    const values = String(vary || '').split(',').map((value) => value.trim()).filter(Boolean);
    if (!values.some((value) => value.toLowerCase() === 'accept-encoding')) values.push('Accept-Encoding');

    return values.join(', ');
}

function qualifiesForGzip(req, contentType, length) {
    return req.method !== 'HEAD'
        && acceptsGzip(req)
        && GZIP_TYPES.has(baseType(contentType))
        && (length === null || length >= GZIP_MIN_LENGTH);
}

function sendBody(req, res, target, start, end, compress) {
    if (req.method === 'HEAD') {
        res.end();

        return;
    }

    const stream = createReadStream(target, { start, end });
    stream.on('error', () => res.destroy());
    res.on('close', () => stream.destroy());

    if (!compress) {
        stream.pipe(res);

        return;
    }

    const gzip = createGzip({ level: GZIP_LEVEL });
    gzip.on('error', () => res.destroy());
    stream.pipe(gzip).pipe(res);
}

async function serveStatic(req, res, pathname, file) {
    let info;

    try {
        info = await stat(file.target);
    } catch (_) {
        return false;
    }

    if (!info.isFile()) return false;

    const size = info.size;
    const etag = `"${size.toString(16)}-${Math.floor(info.mtimeMs).toString(16)}"`;
    const headers = {
        'Content-Type': file.contentType,
        'Accept-Ranges': 'bytes',
        'Cache-Control': cacheControlFor(pathname),
        ETag: etag,
        'Last-Modified': new Date(info.mtimeMs).toUTCString(),
        'X-Content-Type-Options': 'nosniff',
    };

    if (isNotModified(req, etag, info.mtimeMs)) {
        res.writeHead(304, headers);
        res.end();

        return true;
    }

    const ifRange = req.headers['if-range'];
    const rangeUsable = !ifRange || ifRange.trim() === etag;
    const range = req.headers.range && rangeUsable
        ? parseRange(req.headers.range, size)
        : { kind: 'ignore' };

    if (range.kind === 'unsatisfiable') {
        res.writeHead(416, { ...headers, 'Content-Range': `bytes */${size}`, 'Content-Length': '0' });
        res.end();

        return true;
    }

    // A response nginx satisfies with a range is never gzipped, so a 206 always
    // leaves here as identity and only the full 200 below can be compressed.
    if (range.kind === 'partial') {
        res.writeHead(206, {
            ...headers,
            'Content-Range': `bytes ${range.start}-${range.end}/${size}`,
            'Content-Length': String(range.end - range.start + 1),
        });
        sendBody(req, res, file.target, range.start, range.end, false);

        return true;
    }

    if (qualifiesForGzip(req, file.contentType, size)) {
        res.writeHead(200, {
            ...headers,
            'Content-Encoding': 'gzip',
            Vary: withAcceptEncoding(headers.Vary),
        });
        sendBody(req, res, file.target, 0, Math.max(size - 1, 0), true);

        return true;
    }

    res.writeHead(200, { ...headers, 'Content-Length': String(size) });
    sendBody(req, res, file.target, 0, Math.max(size - 1, 0), false);

    return true;
}

function stripHopByHop(headers) {
    const copy = { ...headers };
    for (const name of HOP_BY_HOP) delete copy[name];

    return copy;
}

// `Host` travels verbatim: the application builds its asset URLs from the request
// root, so rewriting it would point every subresource at the upstream and past
// this origin's `Range` and cache handling.
function proxy(req, res) {
    const upstreamRequest = http.request(
        {
            protocol: UPSTREAM.protocol,
            hostname: UPSTREAM.hostname,
            port: UPSTREAM.port,
            method: req.method,
            path: req.url,
            headers: stripHopByHop(req.headers),
        },
        (upstreamResponse) => {
            const headers = stripHopByHop(upstreamResponse.headers);
            const status = upstreamResponse.statusCode || 502;
            const declared = headers['content-length'];
            const compress = status === 200
                && !headers['content-encoding']
                && qualifiesForGzip(req, headers['content-type'], declared === undefined ? null : Number(declared));

            upstreamResponse.on('error', () => res.destroy());
            res.on('close', () => upstreamResponse.destroy());

            if (!compress) {
                res.writeHead(status, headers);
                upstreamResponse.pipe(res);

                return;
            }

            delete headers['content-length'];
            headers['content-encoding'] = 'gzip';
            headers.vary = withAcceptEncoding(headers.vary);
            res.writeHead(status, headers);

            const gzip = createGzip({ level: GZIP_LEVEL });
            gzip.on('error', () => res.destroy());
            upstreamResponse.pipe(gzip).pipe(res);
        },
    );

    upstreamRequest.on('error', () => {
        if (!res.headersSent) res.writeHead(502, { 'Content-Type': 'text/plain; charset=utf-8' });
        res.end('upstream unavailable');
    });

    req.on('error', () => upstreamRequest.destroy());
    req.pipe(upstreamRequest);
}

// What this origin claims to mirror, in the shape tests/js/range-origin-policy.test.mjs
// can compare with the committed nginx files.
export function policy() {
    return {
        gzipLevel: GZIP_LEVEL,
        gzipMinLength: GZIP_MIN_LENGTH,
        gzipTypes: [...GZIP_TYPES],
        cacheControl: {
            build: cacheControlFor('/build/assets/app.js'),
            unhashed: cacheControlFor('/assets/tug-of-war/main.mp4'),
            hashedMedia: cacheControlFor('/assets/tug-of-war/main.43ffad29.mp4'),
        },
    };
}

function start() {
    const server = http.createServer((req, res) => {
        res.on('error', () => {});

        const pathname = new URL(req.url, 'http://origin.invalid').pathname;
        const file = req.method === 'GET' || req.method === 'HEAD' ? resolvePublicFile(pathname) : null;

        if (!file) {
            proxy(req, res);

            return;
        }

        serveStatic(req, res, pathname, file)
            .then((served) => {
                if (!served) proxy(req, res);
            })
            .catch(() => {
                if (!res.headersSent) res.writeHead(500, { 'Content-Type': 'text/plain; charset=utf-8' });
                res.end('origin failure');
            });
    });

    server.on('clientError', (_error, socket) => socket.destroy());

    server.listen(PORT, '127.0.0.1', () => {
        console.log(`range-origin listening on http://127.0.0.1:${PORT} -> ${UPSTREAM.origin}`);
    });

    for (const signal of ['SIGINT', 'SIGTERM']) {
        process.on(signal, () => {
            server.close(() => process.exit(0));
            setTimeout(() => process.exit(0), 2000).unref();
        });
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) start();
