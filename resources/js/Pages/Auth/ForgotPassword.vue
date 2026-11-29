<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Mail, ArrowLeft, Send } from 'lucide-vue-next';

defineProps({
    status: {
        type: String,
    },
});

const form = useForm({
    email: '',
});

const submit = () => {
    form.post(route('password.email'));
};
</script>

<template>
    <GuestLayout>
        <Head title="Forgot Password" />

        <h1 class="text-center text-xl font-extrabold tracking-tight text-forest-deep">
            Forgot your password?
        </h1>
        <p class="mt-1.5 text-center text-sm text-stone-500">
            Enter the email you signed up with and we will send you a link to choose a new password.
        </p>

        <div
            v-if="status"
            class="mt-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm font-medium text-emerald-700"
        >
            {{ status }}
        </div>

        <form @submit.prevent="submit" class="mt-6">
            <label for="email" class="mb-1.5 block text-sm font-semibold text-forest-deep">
                Email Address
            </label>

            <div class="relative">
                <Mail class="pointer-events-none absolute left-3.5 top-1/2 h-5 w-5 -translate-y-1/2 text-forest/70" aria-hidden="true" />
                <input
                    id="email"
                    type="email"
                    v-model="form.email"
                    required
                    autofocus
                    autocomplete="username"
                    placeholder="you@email.ph"
                    class="w-full rounded-lg border border-warm/70 px-11 py-3 text-[16px] text-forest-deep shadow-sm transition-colors duration-150 placeholder:text-stone-400 focus:border-forest/60 focus:outline-none focus:ring-2 focus:ring-forest/25"
                />
            </div>
            <p v-if="form.errors.email" class="mt-1.5 text-xs font-semibold text-red-600">
                {{ form.errors.email }}
            </p>

            <button
                type="submit"
                class="mt-5 flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-forest font-bold text-white transition-all duration-150 hover:bg-forest-dark active:scale-[0.98] disabled:opacity-40"
                :disabled="form.processing"
            >
                <Send class="h-4 w-4" />
                {{ form.processing ? 'Sending…' : 'Email me a reset link' }}
            </button>
        </form>

        <Link
            :href="route('login')"
            class="mt-5 flex items-center justify-center gap-1.5 text-sm font-semibold text-forest transition-colors duration-150 hover:text-forest-dark"
        >
            <ArrowLeft class="h-4 w-4" />
            Back to log in
        </Link>
    </GuestLayout>
</template>
