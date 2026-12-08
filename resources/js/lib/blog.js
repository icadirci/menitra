/**
 * Blog post page (resources/views/marketing/blog/show.blade.php): reading
 * progress, the active table-of-contents entry and the mobile CTA bar.
 * Registered as Alpine.data('blogArticle') before Alpine starts.
 *
 * Everything degrades without JS: the TOC links are plain anchors, side CTAs
 * also render below the text, only the bar and the progress need script.
 */
export function blogArticle({ storageKey }) {
    return {
        progress: 0,
        active: null,
        showBar: false,
        dismissed: false,

        init() {
            try {
                this.dismissed = window.sessionStorage.getItem(storageKey) === '1';
            } catch {
                // Storage blocked (private mode): the bar can still be closed for this page view.
            }

            let frame = null;
            const update = () => {
                frame = null;
                this.measure();
            };
            const schedule = () => {
                frame ??= window.requestAnimationFrame(update);
            };

            window.addEventListener('scroll', schedule, { passive: true });
            window.addEventListener('resize', schedule, { passive: true });
            this.measure();
            this.observeHeadings();
        },

        measure() {
            const article = this.$refs.article;
            if (!article) {
                return;
            }

            const rect = article.getBoundingClientRect();
            const readable = Math.max(1, article.offsetHeight - window.innerHeight * 0.6);
            const read = Math.min(Math.max(-rect.top + window.innerHeight * 0.2, 0), readable);
            this.progress = read / readable;

            // The bar shows after a quarter of the article and hides once the end CTA comes into view.
            const endTop = this.$refs.end?.getBoundingClientRect().top ?? Infinity;
            this.showBar = !this.dismissed && this.progress > 0.25 && endTop > window.innerHeight * 0.85;
        },

        observeHeadings() {
            const headings = this.$refs.article?.querySelectorAll('h2[id], h3[id]') ?? [];
            if (!headings.length || !('IntersectionObserver' in window)) {
                return;
            }

            const observer = new IntersectionObserver(
                (entries) => {
                    for (const entry of entries) {
                        if (entry.isIntersecting) {
                            this.active = entry.target.id;
                        }
                    }
                },
                // A heading becomes active in the upper third of the viewport, below the sticky header.
                { rootMargin: '-96px 0px -66% 0px' },
            );

            headings.forEach((heading) => observer.observe(heading));
        },

        dismissBar() {
            this.dismissed = true;
            this.showBar = false;
            try {
                window.sessionStorage.setItem(storageKey, '1');
            } catch {
                // See init().
            }
        },
    };
}

export function registerBlog() {
    document.addEventListener('alpine:init', () => {
        window.Alpine.data('blogArticle', blogArticle);
    });
}
