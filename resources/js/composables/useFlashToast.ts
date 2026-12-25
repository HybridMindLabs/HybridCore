import { onMounted, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useToast } from '@/composables/useToast';

export function useFlashToast() {
    const page = usePage<{ flash?: { success?: string | null; error?: string | null } }>();
    const { toast } = useToast();

    function showFlash(flash: { success?: string | null; error?: string | null } | undefined) {
        if (flash?.success) toast(flash.success, 'success');
        if (flash?.error) toast(flash.error, 'error');
    }

    onMounted(() => {
        showFlash(page.props.flash);
        watch(() => page.props.flash, showFlash, { deep: true });
    });
}
