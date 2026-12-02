import { cleanPdfText } from './utils';
import { loadJsPdfModule } from '../pdf-lazy';
import { assetUrl } from '../lib/asset-base';

const PDF_FONT_FAMILY = 'EduGamesPdf';
const PDF_ACCENT_COLOR = [47, 107, 255];
const PDF_RULE_COLOR = [214, 219, 230];
const PDF_MUTED_COLOR = [107, 114, 128];
const PDF_FONT_SOURCES = [
    {
        filename: 'edugames-pdf-regular.ttf',
        style: 'normal',
        url: assetUrl('/assets/create/worksheet/assets/fonts/arial.ttf'),
    },
    {
        filename: 'edugames-pdf-bold.ttf',
        style: 'bold',
        url: assetUrl('/assets/create/worksheet/assets/fonts/arialbd.ttf'),
    },
];

let pdfFontPromise = null;
let jsPdfPromise = null;

export async function ensureJsPdf() {
    if (!jsPdfPromise) {
        jsPdfPromise = loadJsPdfModule()
            .then((module) => {
                const jsPDF = module.jsPDF || module.default?.jsPDF || module.default;

                if (typeof jsPDF !== 'function') {
                    throw new Error('PDF export library failed to load');
                }

                return jsPDF;
            })
            .catch((error) => {
                jsPdfPromise = null;

                if (error instanceof Error && error.message) {
                    throw error;
                }

                throw new Error('PDF export library failed to load');
            });
    }

    return jsPdfPromise;
}

function arrayBufferToBinaryString(buffer) {
    const bytes = new Uint8Array(buffer);
    const chunkSize = 0x8000;
    let binary = '';

    for (let index = 0; index < bytes.length; index += chunkSize) {
        const chunk = bytes.subarray(index, index + chunkSize);
        binary += String.fromCharCode(...chunk);
    }

    return binary;
}

async function loadPdfFonts() {
    if (!pdfFontPromise) {
        pdfFontPromise = Promise.all(PDF_FONT_SOURCES.map(async (font) => {
            const response = await fetch(font.url, { credentials: 'same-origin' });

            if (!response.ok) {
                throw new Error(`PDF font load failed: ${font.filename}`);
            }

            return {
                ...font,
                data: arrayBufferToBinaryString(await response.arrayBuffer()),
            };
        })).catch((error) => {
            pdfFontPromise = null;
            throw error;
        });
    }

    return pdfFontPromise;
}

export async function createPdfDoc(options = {}) {
    const jsPDF = await ensureJsPdf();
    const doc = new jsPDF(options);
    const fonts = await loadPdfFonts();

    fonts.forEach((font) => {
        try {
            doc.addFileToVFS(font.filename, font.data);
        } catch (_error) {
            // Ignore duplicate registrations within the same runtime.
        }

        try {
            doc.addFont(font.filename, PDF_FONT_FAMILY, font.style);
        } catch (_error) {
            // Ignore duplicate registrations within the same runtime.
        }
    });

    return doc;
}

export function setPdfFont(doc, style = 'normal') {
    try {
        doc.setFont(PDF_FONT_FAMILY, style);
    } catch (_error) {
        doc.setFont('helvetica', style);
    }
}

export function fitText(doc, text, width, max = 16, min = 8) {
    for (let size = max; size >= min; size -= 0.5) {
        doc.setFontSize(size);

        if (doc.getTextWidth(String(text || '')) <= width) {
            return size;
        }
    }

    return min;
}

const PDF_SHEET_RULE_Y = 9.6;

export function drawPdfSheetFrame(doc, pageWidth, pageHeight, { margin = 16 } = {}) {
    const contentWidth = Math.max(0, pageWidth - (margin * 2));
    const accentWidth = Math.max(16, Math.min(30, contentWidth * 0.16));

    doc.setFillColor(...PDF_RULE_COLOR);
    doc.rect(margin, PDF_SHEET_RULE_Y, contentWidth, 0.4, 'F');
    doc.setFillColor(...PDF_ACCENT_COLOR);
    doc.rect(margin, PDF_SHEET_RULE_Y - 0.6, accentWidth, 1.6, 'F');
    doc.setFillColor(0, 0, 0);
}

export function fitWrappedPdfText(doc, text, maxWidth, {
    maxFont = 16,
    minFont = 9,
    maxLines = 3,
    fallback = '',
} = {}) {
    const safeText = cleanPdfText(text, fallback);
    let fontSize = maxFont;
    let lines = [safeText];

    while (fontSize >= minFont) {
        doc.setFontSize(fontSize);
        lines = doc.splitTextToSize(safeText, maxWidth);

        if (lines.length <= maxLines) {
            break;
        }

        fontSize -= 0.5;
    }

    if (lines.length > maxLines) {
        lines = lines.slice(0, maxLines);
        let lastLine = String(lines[maxLines - 1] || '');
        doc.setFontSize(fontSize);

        while (lastLine.length > 0 && doc.getTextWidth(`${lastLine}...`) > maxWidth) {
            lastLine = lastLine.slice(0, -1).trimEnd();
        }

        lines[maxLines - 1] = lastLine ? `${lastLine}...` : '...';
    }

    return {
        lines,
        fontSize,
        lineHeight: Math.max(4.4, fontSize * 0.3528 * 1.22),
    };
}

export function drawPdfCenteredTitle(doc, text, centerX, startY, maxWidth, options = {}) {
    const fitted = fitWrappedPdfText(doc, text, maxWidth, options);

    doc.setFontSize(fitted.fontSize);
    fitted.lines.forEach((line, index) => {
        doc.text(String(line), centerX, startY + index * fitted.lineHeight, { align: 'center' });
    });

    return {
        ...fitted,
        endY: startY + Math.max(0, fitted.lines.length - 1) * fitted.lineHeight,
    };
}

export function appendPdfFooters(doc, footerText, {
    margin = 16,
    showPageNumbers = true,
} = {}) {
    const totalPages = doc.internal.getNumberOfPages();

    for (let page = 1; page <= totalPages; page += 1) {
        doc.setPage(page);
        const width = doc.internal.pageSize.getWidth();
        const height = doc.internal.pageSize.getHeight();
        const baseline = height - 8;

        doc.setFillColor(...PDF_RULE_COLOR);
        doc.rect(margin, baseline - 5.4, Math.max(0, width - (margin * 2)), 0.3, 'F');
        doc.setFillColor(0, 0, 0);

        setPdfFont(doc, 'normal');
        doc.setFontSize(10);
        doc.setTextColor(...PDF_MUTED_COLOR);
        doc.text(cleanPdfText(footerText, 'EduGames.uz'), margin, baseline);

        if (showPageNumbers) {
            doc.text(`${page} / ${totalPages}`, width - margin, baseline, { align: 'right' });
        }
    }

    doc.setTextColor(0, 0, 0);
}
