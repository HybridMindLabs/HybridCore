<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Send } from '@lucide/vue';
import { ref } from 'vue';
import { inputClass, type SettingsForm } from '../settingsForm';

defineProps<{ form: SettingsForm }>();

// Shown on the legal pages and invoices. Shops in the EU have to show who
// the seller is and how to reach them.
const businessFields = [
    { key: 'business_name', label: 'Legal name', placeholder: 'Example Ltd', hint: 'Person or company that runs the site. Defaults to the site name.' },
    { key: 'business_registration', label: 'Company number', placeholder: '123456789', hint: 'For example the EIK/BULSTAT in Bulgaria.' },
    { key: 'business_vat', label: 'VAT number', placeholder: 'BG123456789', hint: 'Leave empty if you are not registered for VAT.' },
    { key: 'business_email', label: 'Contact email', placeholder: 'support@example.com', hint: 'Published on the legal pages and invoices. Leave empty to point people to the contact page.' },
    { key: 'business_phone', label: 'Phone', placeholder: '+359 …', hint: '' },
] as const;

const testEmailAddress = ref('');
const testEmailSending = ref(false);

function sendTestEmail() {
    if (!testEmailAddress.value || testEmailSending.value) return;
    testEmailSending.value = true;
    router.post(route('admin.settings.test-email'), { email: testEmailAddress.value }, {
        preserveScroll: true,
        preserveState: true,
        onFinish: () => { testEmailSending.value = false; },
    });
}
</script>

<template>
    <div class="flex flex-col gap-5">
        <div class="bg-admin-surface border border-zinc-800/70 rounded-xl p-5 flex flex-col">
            <h3 class="text-zinc-100 text-sm font-semibold mb-4">Contact Form</h3>

            <div class="flex flex-col gap-1.5 py-3 border-t border-zinc-800/70">
                <label for="set-contact-email" class="text-zinc-400 text-xs font-medium">Recipient email</label>
                <input
                    id="set-contact-email"
                    v-model="form.contact_recipient_email"
                    type="email"
                    placeholder="admin@example.com"
                    :class="[inputClass, form.errors.contact_recipient_email ? 'border-red-500' : '']"
                />
                <p class="text-zinc-600 text-xs">Where contact form submissions are sent via email.</p>
                <p v-if="form.errors.contact_recipient_email" class="text-xs text-red-400">{{ form.errors.contact_recipient_email }}</p>
            </div>
        </div>

        <div class="bg-admin-surface border border-zinc-800/70 rounded-xl p-5 flex flex-col">
            <h3 class="text-zinc-100 text-sm font-semibold mb-1">Business Details</h3>
            <p class="text-zinc-600 text-xs mb-2">Shown on the legal pages and invoices. Anything left empty shows as "not provided yet".</p>

            <div v-for="field in businessFields" :key="field.key" class="flex flex-col gap-1.5 py-3 border-t border-zinc-800/70">
                <label :for="`set-${field.key}`" class="text-zinc-400 text-xs font-medium">{{ field.label }}</label>
                <input
                    :id="`set-${field.key}`"
                    v-model="form[field.key]"
                    :type="field.key === 'business_email' ? 'email' : 'text'"
                    :placeholder="field.placeholder"
                    :class="[inputClass, form.errors[field.key] ? 'border-red-500' : '']"
                />
                <p v-if="field.hint" class="text-zinc-600 text-xs">{{ field.hint }}</p>
                <p v-if="form.errors[field.key]" class="text-xs text-red-400">{{ form.errors[field.key] }}</p>
            </div>

            <div class="flex flex-col gap-1.5 py-3 border-t border-zinc-800/70">
                <label for="set-business_address" class="text-zinc-400 text-xs font-medium">Registered address</label>
                <textarea
                    id="set-business_address"
                    v-model="form.business_address"
                    rows="2"
                    placeholder="Street, city, postcode, country"
                    :class="[inputClass, form.errors.business_address ? 'border-red-500' : '']"
                />
                <p v-if="form.errors.business_address" class="text-xs text-red-400">{{ form.errors.business_address }}</p>
            </div>
        </div>

        <div class="bg-admin-surface border border-zinc-800/70 rounded-xl p-5">
            <h3 class="text-zinc-100 text-sm font-semibold mb-1">Test Email Delivery</h3>
            <p class="text-zinc-600 text-xs mb-4">Send a test email to verify your SMTP configuration is working correctly.</p>
            <div class="flex gap-2">
                <!-- Enter here must send the test, not submit the whole settings form. -->
                <input
                    v-model="testEmailAddress"
                    type="email"
                    placeholder="you@example.com"
                    aria-label="Test email address"
                    :class="inputClass"
                    @keydown.enter.prevent="sendTestEmail"
                />
                <button
                    type="button"
                    class="flex items-center gap-1.5 px-4 py-2 rounded-lg text-sm font-semibold bg-blue-600 text-white hover:bg-blue-500 transition-colors shrink-0 disabled:opacity-50"
                    :disabled="testEmailSending || !testEmailAddress"
                    @click="sendTestEmail"
                >
                    <Send :size="13" :stroke-width="1.75" />
                    {{ testEmailSending ? 'Sending…' : 'Send Test' }}
                </button>
            </div>
        </div>
    </div>
</template>
