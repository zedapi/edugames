import fs from 'node:fs/promises';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import QRCode from 'qrcode';
import { chromium } from '@playwright/test';

const root = process.cwd();
const outDir = path.join(root, 'public/images/business-card');
const logoBlack = await fs.readFile(path.join(root, 'public/images/logo/logo-horizontal-b.svg'), 'utf8');
const logoWhite = await fs.readFile(path.join(root, 'public/images/logo/logo-horizontal-w.svg'), 'utf8');
const qrSvg = await QRCode.toString('https://www.edugames.uz', {
  type: 'svg',
  errorCorrectionLevel: 'H',
  margin: 1,
  color: {
    dark: '#111827',
    light: '#ffffff',
  },
});

const dataUri = (value) => `data:image/svg+xml;base64,${Buffer.from(value).toString('base64')}`;
const logoBlackUri = dataUri(logoBlack);
const logoWhiteUri = dataUri(logoWhite);
const qrUri = dataUri(qrSvg);

const sharedDefs = `
  <defs>
    <linearGradient id="frontBg" x1="0" y1="0" x2="1050" y2="600" gradientUnits="userSpaceOnUse">
      <stop stop-color="#f8fafc"/>
      <stop offset="0.58" stop-color="#eefcf8"/>
      <stop offset="1" stop-color="#fff8e1"/>
    </linearGradient>
    <linearGradient id="backBg" x1="0" y1="0" x2="1050" y2="600" gradientUnits="userSpaceOnUse">
      <stop stop-color="#0f172a"/>
      <stop offset="0.58" stop-color="#113f67"/>
      <stop offset="1" stop-color="#0f766e"/>
    </linearGradient>
    <pattern id="grid" width="48" height="48" patternUnits="userSpaceOnUse">
      <path d="M48 0H0V48" fill="none" stroke="#0f172a" stroke-width="1" opacity="0.06"/>
    </pattern>
    <filter id="softShadow" x="-20%" y="-20%" width="140%" height="140%">
      <feDropShadow dx="0" dy="18" stdDeviation="18" flood-color="#0f172a" flood-opacity="0.18"/>
    </filter>
    <style>
      .font { font-family: Inter, Segoe UI, Arial, sans-serif; }
      .label { font-size: 28px; font-weight: 700; fill: #0f172a; }
      .muted { font-size: 25px; font-weight: 600; fill: #475569; }
      .white { fill: #ffffff; }
      .soft { fill: #dbeafe; }
      .contact { font-size: 30px; font-weight: 650; fill: #f8fafc; }
      .contact-muted { font-size: 21px; font-weight: 700; fill: #a7f3d0; letter-spacing: 2px; }
    </style>
  </defs>`;

const front = `<?xml version="1.0" encoding="UTF-8"?>
<svg xmlns="http://www.w3.org/2000/svg" width="1050" height="600" viewBox="0 0 1050 600">
  ${sharedDefs}
  <rect width="1050" height="600" rx="34" fill="url(#frontBg)"/>
  <rect width="1050" height="600" fill="url(#grid)"/>
  <circle cx="912" cy="96" r="128" fill="#38bdf8" opacity="0.16"/>
  <circle cx="956" cy="478" r="172" fill="#facc15" opacity="0.18"/>
  <circle cx="88" cy="520" r="118" fill="#34d399" opacity="0.16"/>
  <path d="M782 125h54v54h-54zM860 179h42v42h-42zM747 225h32v32h-32z" fill="#0ea5e9" opacity="0.16"/>
  <path d="M122 128l38-24 39 24v45l-39 24-38-24z" fill="#22c55e" opacity="0.17"/>
  <path d="M177 242h78M216 203v78" stroke="#f59e0b" stroke-width="18" stroke-linecap="round" opacity="0.22"/>
  <image href="${logoBlackUri}" x="78" y="70" width="410" height="66" preserveAspectRatio="xMinYMid meet"/>
  <text class="font label" x="82" y="244">Qobiljon Boltaboev</text>
  <text class="font muted" x="84" y="288">CEO / Founder</text>
  <path d="M82 330h132" stroke="#0ea5e9" stroke-width="8" stroke-linecap="round"/>
  <text class="font" x="82" y="397" font-size="38" font-weight="800" fill="#0f172a">Ta’limiy o‘yinlar va</text>
  <text class="font" x="82" y="443" font-size="38" font-weight="800" fill="#0f172a">dars materiallari</text>
  <text class="font" x="82" y="489" font-size="30" font-weight="700" fill="#0f766e">bitta platformada.</text>
  <g transform="translate(682 110)" filter="url(#softShadow)">
    <rect x="0" y="0" width="244" height="244" rx="46" fill="#ffffff"/>
    <path d="M80 76h84M80 122h84M80 168h84" stroke="#0f172a" stroke-width="12" stroke-linecap="round"/>
    <circle cx="44" cy="76" r="13" fill="#38bdf8"/>
    <circle cx="44" cy="122" r="13" fill="#22c55e"/>
    <circle cx="44" cy="168" r="13" fill="#f59e0b"/>
  </g>
  <text class="font" x="678" y="418" font-size="28" font-weight="800" fill="#0f172a">edugames.uz</text>
  <text class="font" x="678" y="456" font-size="22" font-weight="650" fill="#64748b">interactive learning platform</text>
</svg>`;

const back = `<?xml version="1.0" encoding="UTF-8"?>
<svg xmlns="http://www.w3.org/2000/svg" width="1050" height="600" viewBox="0 0 1050 600">
  ${sharedDefs}
  <rect width="1050" height="600" rx="34" fill="url(#backBg)"/>
  <rect width="1050" height="600" fill="url(#grid)" opacity="0.45"/>
  <circle cx="165" cy="112" r="145" fill="#22c55e" opacity="0.14"/>
  <circle cx="888" cy="498" r="180" fill="#facc15" opacity="0.16"/>
  <circle cx="1010" cy="42" r="125" fill="#38bdf8" opacity="0.2"/>
  <image href="${logoWhiteUri}" x="72" y="64" width="390" height="64" preserveAspectRatio="xMinYMid meet"/>
  <text class="font" x="76" y="186" font-size="30" font-weight="750" fill="#e0f2fe">Ta’limiy o‘yinlar va dars materiallari</text>
  <text class="font" x="76" y="224" font-size="30" font-weight="750" fill="#e0f2fe">bitta platformada.</text>
  <g class="font" transform="translate(76 294)">
    <text class="contact-muted" x="0" y="0">ALOQA</text>
    <text class="contact" x="0" y="55">+998 95 155 03 31</text>
    <text class="contact" x="0" y="104">admin@edugames.uz</text>
    <text class="contact" x="0" y="153">Instagram: @edugamesuz</text>
    <text class="contact" x="0" y="202">Telegram: @edugamesuz</text>
    <text class="contact" x="0" y="251">www.edugames.uz</text>
  </g>
  <g transform="translate(724 154)" filter="url(#softShadow)">
    <rect x="0" y="0" width="246" height="302" rx="32" fill="#ffffff"/>
    <image href="${qrUri}" x="23" y="23" width="200" height="200" preserveAspectRatio="xMidYMid meet"/>
    <text class="font" x="123" y="263" text-anchor="middle" font-size="24" font-weight="800" fill="#0f172a">Saytga o‘tish</text>
  </g>
</svg>`;

await fs.mkdir(outDir, { recursive: true });
const frontPath = path.join(outDir, 'qobiljon-boltaboev-front.svg');
const backPath = path.join(outDir, 'qobiljon-boltaboev-back.svg');
const frontPngPath = path.join(outDir, 'qobiljon-boltaboev-front.png');
const backPngPath = path.join(outDir, 'qobiljon-boltaboev-back.png');
const previewPngPath = path.join(outDir, 'qobiljon-boltaboev-preview.png');
await fs.writeFile(frontPath, front);
await fs.writeFile(backPath, back);

const browser = await chromium.launch();
const renderSide = async (sourcePath, targetPath) => {
  const sidePage = await browser.newPage({ viewport: { width: 1050, height: 600 }, deviceScaleFactor: 1 });
  await sidePage.goto(pathToFileURL(sourcePath).href);
  await sidePage.screenshot({ path: targetPath, timeout: 60000 });
  await sidePage.close();
};
await renderSide(frontPath, frontPngPath);
await renderSide(backPath, backPngPath);

const page = await browser.newPage({ viewport: { width: 2260, height: 760 }, deviceScaleFactor: 1 });
const frontUrl = `data:image/png;base64,${(await fs.readFile(frontPngPath)).toString('base64')}`;
const backUrl = `data:image/png;base64,${(await fs.readFile(backPngPath)).toString('base64')}`;
await page.setContent(`<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    html, body { margin: 0; width: 2260px; height: 760px; background: #e5e7eb; }
    body { font-family: Inter, Segoe UI, Arial, sans-serif; color: #0f172a; }
    .label { position: absolute; top: 38px; font-size: 34px; font-weight: 800; }
    .front-label { left: 88px; }
    .back-label { left: 1224px; }
    img { position: absolute; top: 104px; width: 1050px; height: 600px; border-radius: 34px; box-shadow: 0 24px 48px rgb(17 24 39 / 0.18); }
    .front { left: 80px; }
    .back { left: 1216px; }
  </style>
</head>
<body>
  <div class="label front-label">Old tomon</div>
  <div class="label back-label">Orqa tomon</div>
  <img class="front" src="${frontUrl}" alt="Front side">
  <img class="back" src="${backUrl}" alt="Back side">
</body>
</html>`);
await page.locator('img.back').waitFor({ state: 'visible' });
await page.waitForFunction(() => Array.from(document.images).every((image) => image.complete && image.naturalWidth > 0));
await page.screenshot({ path: previewPngPath, fullPage: true, timeout: 60000 });
await browser.close();

console.log(previewPngPath);
