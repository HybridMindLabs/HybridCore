import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue';

/**
 * Tracks reading progress (0–100) and back-to-top visibility for a long-form
 * element without forcing layout reflows on every scroll frame.
 */
export function useReadingProgress(targetEl: Ref<HTMLElement | null>) {
    const readingProgress = ref(0);
    const showBackToTop = ref(false);

    let start = 0;
    let scrollable = 0;
    let ticking = false;
    let resizeObserver: ResizeObserver | null = null;

    function measure() {
        const el = targetEl.value;
        if (!el) return;
        start = el.offsetTop;
        scrollable = el.offsetHeight - window.innerHeight;
    }

    function compute() {
        ticking = false;
        const y = window.scrollY;
        showBackToTop.value = y > window.innerHeight;

        if (scrollable <= 0) {
            readingProgress.value = y > start ? 100 : 0;
        } else {
            readingProgress.value = Math.min(100, Math.max(0, Math.round(((y - start) / scrollable) * 100)));
        }
    }

    function onScroll() {
        if (ticking) return;
        ticking = true;
        requestAnimationFrame(compute);
    }

    function onResize() {
        measure();
        onScroll();
    }

    onMounted(() => {
        measure();
        compute();
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', onResize, { passive: true });
        if (targetEl.value && typeof ResizeObserver !== 'undefined') {
            resizeObserver = new ResizeObserver(onResize);
            resizeObserver.observe(targetEl.value);
        }
    });

    onBeforeUnmount(() => {
        window.removeEventListener('scroll', onScroll);
        window.removeEventListener('resize', onResize);
        resizeObserver?.disconnect();
    });

    function backToTop() {
        const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
        window.scrollTo({ top: 0, behavior: reducedMotion ? 'auto' : 'smooth' });
    }

    return { readingProgress, showBackToTop, backToTop };
}
