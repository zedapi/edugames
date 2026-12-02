let cachedBase = null;

const readBase = () => {
    const meta = document.querySelector('meta[name="asset-base"]');
    const value = typeof meta?.content === 'string' ? meta.content.trim() : '';

    return value.replace(/\/+$/, '');
};

export const assetUrl = (path) => {
    if (cachedBase === null) {
        cachedBase = readBase();
    }

    return cachedBase + (path.startsWith('/') ? path : `/${path}`);
};
