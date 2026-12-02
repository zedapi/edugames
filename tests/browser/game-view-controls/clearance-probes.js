export function coveredControls() {
    const cluster = document.querySelector('.view-controls');
    const style = cluster ? getComputedStyle(cluster) : null;

    if (!cluster || style.display === 'none' || style.visibility === 'hidden') {
        return [];
    }

    const shown = (node) => {
        for (let current = node; current && current !== cluster.parentElement; current = current.parentElement) {
            const currentStyle = getComputedStyle(current);

            if (Number(currentStyle.opacity) === 0 || currentStyle.visibility === 'hidden') {
                return false;
            }
        }

        return true;
    };

    const parts = [...cluster.querySelectorAll('button, a[href], .view-label')]
        .filter(shown)
        .map((node) => node.getBoundingClientRect())
        .filter((rect) => rect.width > 0 && rect.height > 0);

    const visibleRect = (node) => {
        const box = node.getBoundingClientRect();
        const rect = { left: box.left, top: box.top, right: box.right, bottom: box.bottom };

        for (let ancestor = node.parentElement; ancestor && ancestor !== document.documentElement; ancestor = ancestor.parentElement) {
            const ancestorStyle = getComputedStyle(ancestor);

            if (ancestorStyle.overflowX !== 'visible' || ancestorStyle.overflowY !== 'visible') {
                const clip = ancestor.getBoundingClientRect();
                rect.left = Math.max(rect.left, clip.left);
                rect.top = Math.max(rect.top, clip.top);
                rect.right = Math.min(rect.right, clip.right);
                rect.bottom = Math.min(rect.bottom, clip.bottom);
            }

            if (ancestorStyle.position === 'fixed') {
                break;
            }
        }

        return rect;
    };

    const hits = [];

    for (const target of document.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, [role=button]')) {
        if (cluster.contains(target) || target.closest('[hidden], [inert]')) {
            continue;
        }

        const targetStyle = getComputedStyle(target);

        if (targetStyle.visibility === 'hidden' || Number(targetStyle.opacity) === 0) {
            continue;
        }

        const rect = visibleRect(target);

        if (rect.right - rect.left <= 0 || rect.bottom - rect.top <= 0) {
            continue;
        }

        for (const part of parts) {
            const width = Math.min(part.right, rect.right) - Math.max(part.left, rect.left);
            const height = Math.min(part.bottom, rect.bottom) - Math.max(part.top, rect.top);

            if (width > 0.5 && height > 0.5) {
                const label = (target.id && `#${target.id}`) || `${target.tagName.toLowerCase()}.${String(target.className).split(' ')[0]}`;
                hits.push(`${label} ${Math.round(width)}x${Math.round(height)}`);
                break;
            }
        }
    }

    return hits;
}

export async function scrollEveryScrollerToEnd(page) {
    await page.evaluate(() => {
        for (const node of [document.scrollingElement, ...document.querySelectorAll('*')]) {
            if (node.scrollHeight > node.clientHeight + 1) {
                node.scrollTop = node.scrollHeight;
            }
        }
    });
    await page.waitForTimeout(300);
}

export async function barabanBand(page) {
    return page.evaluate(() => {
        const shell = document.getElementById('barabanShell');
        const shellBox = shell.getBoundingClientRect();
        const cluster = document.querySelector('.view-controls').getBoundingClientRect();
        const banner = document.getElementById('cookieConsentBanner');
        const card = banner && !banner.hidden ? banner.querySelector('.edugames-cookie-consent__card').getBoundingClientRect() : null;

        return {
            contentBottom: shellBox.bottom - parseFloat(getComputedStyle(shell).paddingBottom),
            clusterTop: cluster.top,
            clusterBottom: cluster.bottom,
            bannerTop: card ? card.top : null,
        };
    });
}
