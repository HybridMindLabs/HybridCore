<script setup lang="ts">
import ImageField from '@/components/Admin/PageBuilder/ImageField.vue';
import { inputClass, type SettingsForm } from '../settingsForm';

defineProps<{ form: SettingsForm; appName: string }>();
</script>

<template>
    <div class="flex flex-col gap-4">
        <div class="bg-admin-surface border border-zinc-800/70 rounded-xl p-5 flex flex-col gap-4">
            <h3 class="text-zinc-100 text-sm font-semibold">Logo</h3>
            <p class="text-zinc-600 text-xs -mt-2">Replaces the site name in the header. Without one, the name is shown as text.</p>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
                <div class="flex flex-col gap-1.5">
                    <label class="text-zinc-400 text-xs font-medium">Logo <span class="text-zinc-600 font-normal">— light theme, and dark too unless set below</span></label>
                    <ImageField v-model="form.branding_logo" :input-class="inputClass" />
                    <p v-if="form.errors.branding_logo" class="text-red-400 text-xs">{{ form.errors.branding_logo }}</p>
                </div>
                <div class="flex flex-col gap-1.5">
                    <label class="text-zinc-400 text-xs font-medium">Logo for the dark theme <span class="text-zinc-600 font-normal">— optional</span></label>
                    <ImageField v-model="form.branding_logo_dark" :input-class="inputClass" />
                    <p v-if="form.errors.branding_logo_dark" class="text-red-400 text-xs">{{ form.errors.branding_logo_dark }}</p>
                </div>
            </div>
            <p class="text-zinc-600 text-xs">A wide PNG or WebP with a transparent background works best; it is shown 32 px tall.</p>

            <!-- How the header will look, on both themes -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="flex h-14 items-center rounded-lg border border-zinc-200 bg-white px-4">
                    <img v-if="form.branding_logo" :src="form.branding_logo" alt="" class="h-8 w-auto max-w-[180px] object-contain" />
                    <span v-else class="text-[17px] font-black tracking-tight text-zinc-900">{{ appName }}</span>
                </div>
                <div class="flex h-14 items-center rounded-lg border border-zinc-800 bg-[#09090b] px-4">
                    <img v-if="form.branding_logo_dark || form.branding_logo" :src="form.branding_logo_dark || form.branding_logo" alt="" class="h-8 w-auto max-w-[180px] object-contain" />
                    <span v-else class="text-[17px] font-black tracking-tight text-white">{{ appName }}</span>
                </div>
            </div>
        </div>

        <div class="bg-admin-surface border border-zinc-800/70 rounded-xl p-5 flex flex-col gap-4">
            <h3 class="text-zinc-100 text-sm font-semibold">Favicon</h3>
            <p class="text-zinc-600 text-xs -mt-2">The icon in the browser tab and on a phone's home screen. Square, at least 192×192 px.</p>
            <ImageField v-model="form.branding_favicon" :input-class="inputClass" />
            <p v-if="form.errors.branding_favicon" class="text-red-400 text-xs">{{ form.errors.branding_favicon }}</p>
        </div>
    </div>
</template>
