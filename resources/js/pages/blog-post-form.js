import '../../css/pages/blog-post-form.css';
import Quill from 'quill';
import 'quill/dist/quill.snow.css';

const transliterationMap = {
    а: 'a', б: 'b', в: 'v', г: 'g', д: 'd', е: 'e', ё: 'yo', ж: 'j', з: 'z',
    и: 'i', й: 'y', к: 'k', л: 'l', м: 'm', н: 'n', о: 'o', п: 'p', р: 'r',
    с: 's', т: 't', у: 'u', ф: 'f', х: 'x', ц: 's', ч: 'ch', ш: 'sh', щ: 'sh',
    ъ: '', ы: 'i', ь: '', э: 'e', ю: 'yu', я: 'ya', ў: 'o', қ: 'q', ғ: 'g', ҳ: 'h',
};

const CONTENT_SYNC_DEBOUNCE_MS = 300;

window.blogPostForm = (config = {}) => ({
    published: Boolean(config.published),
    scheduleOpen: Boolean(config.scheduleOpen),
    initialContent: typeof config.initialContent === 'string' ? config.initialContent : '',
    contentPlaceholder: typeof config.contentPlaceholder === 'string' ? config.contentPlaceholder : '',
    contentSyncTimer: null,
    slugTouched: false,
    metaTitleTouched: false,
    metaDescriptionTouched: false,
    init() {
        const slugInput = document.getElementById('blog-post-slug');
        const metaTitleInput = document.getElementById('blog-post-meta-title');
        const metaDescriptionInput = document.getElementById('blog-post-meta-description');

        this.slugTouched = Boolean(slugInput?.value);
        this.metaTitleTouched = Boolean(metaTitleInput?.value);
        this.metaDescriptionTouched = Boolean(metaDescriptionInput?.value);
        this.syncCategories();
        this.bindMetaInputs();
        void this.initEditor();
    },
    toggleSchedule() {
        this.scheduleOpen = !this.scheduleOpen;

        if (this.scheduleOpen) {
            this.published = true;
        }
    },
    transliterate(value) {
        return String(value || '').toLowerCase().replace(/[а-яёўқғҳ]/g, (char) => transliterationMap[char] ?? char);
    },
    normalizeText(value) {
        return String(value || '')
            .replace(/\s+/g, ' ')
            .trim();
    },
    limitText(value, limit) {
        const normalized = this.normalizeText(value);

        return normalized.length > limit ? normalized.slice(0, limit).trim() : normalized;
    },
    slugify(value) {
        return this.transliterate(value)
            .normalize('NFKD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '');
    },
    syncSlug() {
        const titleInput = document.getElementById('blog-post-title');
        const slugInput = document.getElementById('blog-post-slug');

        if (!titleInput || !slugInput || this.slugTouched) {
            return;
        }

        slugInput.value = this.slugify(titleInput.value);
    },
    syncMetaTitle() {
        const titleInput = document.getElementById('blog-post-title');
        const metaTitleInput = document.getElementById('blog-post-meta-title');

        if (!titleInput || !metaTitleInput || this.metaTitleTouched) {
            return;
        }

        metaTitleInput.value = this.limitText(titleInput.value, 180);
    },
    syncMetaDescription(contentText = '') {
        const excerptInput = document.getElementById('blog-post-excerpt');
        const metaDescriptionInput = document.getElementById('blog-post-meta-description');

        if (!metaDescriptionInput || this.metaDescriptionTouched) {
            return;
        }

        const fallback = excerptInput?.value || (typeof contentText === 'function' ? contentText() : contentText);

        metaDescriptionInput.value = this.limitText(fallback, 320);
    },
    syncCategories() {
        const localeSelect = document.getElementById('blog-post-locale');
        const categorySelect = document.getElementById('blog-post-category');

        if (!localeSelect || !categorySelect) {
            return;
        }

        const locale = localeSelect.value;
        let selectedStillVisible = categorySelect.value === '';

        Array.from(categorySelect.options).forEach((option, index) => {
            if (index === 0) {
                option.hidden = false;
                option.disabled = false;
                return;
            }

            const visible = option.dataset.locale === locale;
            option.hidden = !visible;
            option.disabled = !visible;

            if (visible && option.selected) {
                selectedStillVisible = true;
            }
        });

        if (!selectedStillVisible) {
            categorySelect.value = '';
        }
    },
    bindMetaInputs() {
        const titleInput = document.getElementById('blog-post-title');
        const slugInput = document.getElementById('blog-post-slug');
        const excerptInput = document.getElementById('blog-post-excerpt');
        const metaTitleInput = document.getElementById('blog-post-meta-title');
        const metaDescriptionInput = document.getElementById('blog-post-meta-description');
        const localeSelect = document.getElementById('blog-post-locale');

        titleInput?.addEventListener('input', () => {
            this.syncSlug();
            this.syncMetaTitle();
        });

        slugInput?.addEventListener('input', () => {
            this.slugTouched = slugInput.value.trim() !== '';
        });

        excerptInput?.addEventListener('input', () => {
            this.syncMetaDescription();
        });

        metaTitleInput?.addEventListener('input', () => {
            this.metaTitleTouched = metaTitleInput.value.trim() !== '';
        });

        metaDescriptionInput?.addEventListener('input', () => {
            this.metaDescriptionTouched = metaDescriptionInput.value.trim() !== '';
        });

        localeSelect?.addEventListener('change', () => this.syncCategories());
    },
    initEditor() {
        const editorElement = document.getElementById('blog-content-editor');
        const hiddenInput = document.getElementById('blog-content-input');
        const form = document.getElementById('blog-post-form');

        if (!editorElement || !hiddenInput || !form) {
            return;
        }

        const quill = new Quill(editorElement, {
            theme: 'snow',
            placeholder: this.contentPlaceholder,
            modules: {
                toolbar: [
                    [{ header: [2, 3, 4, false] }],
                    ['bold', 'italic', 'underline', 'strike'],
                    [{ list: 'ordered' }, { list: 'bullet' }],
                    ['blockquote', 'code-block', 'link'],
                    ['clean'],
                ],
            },
        });

        if (this.initialContent) {
            quill.clipboard.dangerouslyPasteHTML(this.initialContent);
        }

        const sync = () => {
            const html = quill.root.innerHTML.trim();
            hiddenInput.value = html === '<p><br></p>' ? '' : html;
            this.syncMetaDescription(() => quill.getText());
        };

        sync();

        quill.on('text-change', () => {
            window.clearTimeout(this.contentSyncTimer);
            this.contentSyncTimer = window.setTimeout(sync, CONTENT_SYNC_DEBOUNCE_MS);
        });

        form.addEventListener('submit', () => {
            window.clearTimeout(this.contentSyncTimer);
            sync();
        });
    },
});
