import { loadPdfSupport } from './pdf-loader';

let pdfSupport = null;
let pdfSupportPromise = null;

function requirePdfSupport() {
    if (!pdfSupport) {
        throw new Error('PDF support is not loaded');
    }

    return pdfSupport;
}

export async function ensurePdfSupport() {
    if (pdfSupport) {
        return pdfSupport;
    }

    if (!pdfSupportPromise) {
        pdfSupportPromise = loadPdfSupport()
            .then((module) => {
                pdfSupport = module;

                return module;
            })
            .catch((error) => {
                pdfSupportPromise = null;
                throw error;
            });
    }

    return pdfSupportPromise;
}

export const appendPdfFooters = (...args) => requirePdfSupport().appendPdfFooters(...args);
export const createPdfDoc = (...args) => requirePdfSupport().createPdfDoc(...args);
export const drawPdfCenteredTitle = (...args) => requirePdfSupport().drawPdfCenteredTitle(...args);
export const drawPdfSheetFrame = (...args) => requirePdfSupport().drawPdfSheetFrame(...args);
export const setPdfFont = (...args) => requirePdfSupport().setPdfFont(...args);
