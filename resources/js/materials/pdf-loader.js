import { loadPdfSupportModule } from '../pdf-lazy';

let pdfSupportPromise = null;

export async function loadPdfSupport() {
    if (!pdfSupportPromise) {
        pdfSupportPromise = loadPdfSupportModule()
            .catch((error) => {
                pdfSupportPromise = null;
                throw error;
            });
    }

    return pdfSupportPromise;
}
