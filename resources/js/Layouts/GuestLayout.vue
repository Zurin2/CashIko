<script setup>
import { Link } from '@inertiajs/vue3';
</script>

<template>
    <div class="flex min-h-dvh flex-col items-center bg-cream px-4 py-10 sm:justify-center sm:py-0">
        <Link href="/" class="shrink-0" aria-label="CashIko">
            <img src="/images/cashiko-logo.svg" alt="CashIko" class="h-20 w-auto select-none object-contain" draggable="false" />
        </Link>

        <div class="mt-6 w-full rounded-2xl bg-white px-6 py-7 shadow-cardlg sm:max-w-md">
            <slot />
        </div>
    </div>
</template>
