window.videoForm = (config = {}) => ({
    embedUrl: '',
    embedOrigin: typeof config.embedOrigin === 'string' ? config.embedOrigin : '',
    locale: typeof config.locale === 'string' && config.locale !== ''
        ? config.locale
        : (document.documentElement.lang || 'uz'),
    published: Boolean(config.published),
    init() {
        this.previewVideo();
    },
    syncSlug() {
        const titleEl = document.getElementById('title');
        const slugEl = this.$refs.slug;

        if (!titleEl || !slugEl || slugEl.value !== '') {
            return;
        }

        slugEl.value = titleEl.value
            .toLowerCase()
            .replace(/[^\w\s-]/g, '')
            .trim()
            .replace(/[\s_]+/g, '-')
            .replace(/-+/g, '-');
    },
    previewVideo() {
        const url = document.getElementById('youtube_url')?.value ?? '';
        const id = this.extractId(url);
        const origin = this.embedOrigin || window.location.origin;

        this.embedUrl = id
            ? `https://www.youtube-nocookie.com/embed/${id}?rel=0&playsinline=1&hl=${encodeURIComponent(this.locale)}&origin=${encodeURIComponent(origin)}`
            : '';
    },
    extractId(url) {
        let matches;

        if ((matches = url.match(/youtu\.be\/([a-zA-Z0-9_-]{11})/))) return matches[1];
        if ((matches = url.match(/[?&]v=([a-zA-Z0-9_-]{11})/))) return matches[1];
        if ((matches = url.match(/\/embed\/([a-zA-Z0-9_-]{11})/))) return matches[1];
        if ((matches = url.match(/\/shorts\/([a-zA-Z0-9_-]{11})/))) return matches[1];
        if ((matches = url.match(/\/live\/([a-zA-Z0-9_-]{11})/))) return matches[1];

        return null;
    },
    togglePublished() {
        this.published = !this.published;
    },
    submitForm(event) {
        event.target.submit();
    },
});
