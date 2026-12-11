<script setup>
/** Receipt after a mock PayMongo confirmation. */
import { Head, Link } from '@inertiajs/vue3'
import { Check, Home, ReceiptText } from 'lucide-vue-next'
import AppLayout from '@/Layouts/AppLayout.vue'
import { peso } from '@/lib/format'
import { t } from '@/lib/i18n'

const props = defineProps({
  payment: Object,
  subscription: Object,
})

const planLabel = (plan) => t(plan === 'premium' ? 'Premium' : 'Basic')
</script>

<template>
  <Head :title="t('Receipt')" />
  <AppLayout>
    <div class="mx-auto max-w-md pb-10">
      <div class="mt-2 flex flex-col items-center text-center">
        <span class="flex h-14 w-14 items-center justify-center rounded-full bg-emerald-50 ring-1 ring-emerald-200">
          <Check class="h-7 w-7 text-emerald-600" />
        </span>
        <h1 class="mt-3 text-2xl font-extrabold tracking-tight text-forest-dark">{{ t('Payment successful') }}</h1>
        <p class="mt-1 text-sm text-forest-muted">
          {{ t('Your {plan} plan is active.', { plan: planLabel(payment.plan) }) }}
        </p>
      </div>

      <section class="mt-5 rounded-2xl border border-warm bg-white p-5 shadow-card">
        <div class="flex items-center justify-between gap-3">
          <div class="flex items-center gap-2">
            <ReceiptText class="h-4 w-4 text-forest" />
            <span class="text-sm font-bold text-forest-dark">{{ t('Receipt') }}</span>
          </div>
          <code class="text-[11px] font-semibold text-forest-muted">{{ payment.reference }}</code>
        </div>

        <dl class="mt-4 space-y-2.5 text-sm">
          <div class="flex justify-between gap-4">
            <dt class="text-forest-muted">{{ planLabel(payment.plan) }}</dt>
            <dd class="font-semibold text-forest-dark">{{ peso(payment.price) }}</dd>
          </div>
          <div v-if="payment.credit > 0" class="flex justify-between gap-4">
            <dt class="text-forest-muted">{{ t('Unused-time credit') }}</dt>
            <dd class="font-semibold text-emerald-700">−{{ peso(payment.credit) }}</dd>
          </div>
          <div v-if="payment.discount > 0" class="flex justify-between gap-4">
            <dt class="text-forest-muted">
              {{ t('Promo discount') }}
              <span v-if="payment.promo_code" class="block text-[11px]">{{ payment.promo_code }}</span>
            </dt>
            <dd class="font-semibold text-emerald-700">−{{ peso(payment.discount) }}</dd>
          </div>
          <div v-if="payment.trial_days > 0" class="flex justify-between gap-4">
            <dt class="text-forest-muted">{{ t('Free days from promo') }}</dt>
            <dd class="font-semibold text-forest">+{{ payment.trial_days }} {{ t('days') }}</dd>
          </div>
          <div class="flex justify-between gap-4 border-t border-warm pt-3">
            <dt class="font-bold text-forest-dark">{{ t('Amount paid') }}</dt>
            <dd class="text-lg font-extrabold text-forest-dark">{{ peso(payment.amount) }}</dd>
          </div>
        </dl>

        <dl class="mt-4 space-y-2 border-t border-warm pt-4 text-[12px]">
          <div class="flex justify-between gap-4">
            <dt class="text-forest-muted">{{ t('Payment method') }}</dt>
            <dd class="font-semibold text-forest-dark">{{ payment.method_label || payment.method }}</dd>
          </div>
          <div class="flex justify-between gap-4">
            <dt class="text-forest-muted">{{ t('Paid on') }}</dt>
            <dd class="font-semibold text-forest-dark">{{ (payment.paid_at || '').slice(0, 10) }}</dd>
          </div>
          <div v-if="payment.starts_at" class="flex justify-between gap-4">
            <dt class="text-forest-muted">{{ t('Cycle') }}</dt>
            <dd class="font-semibold text-forest-dark">{{ payment.starts_at }} → {{ payment.ends_at }}</dd>
          </div>
        </dl>
      </section>

      <div class="mt-5 grid gap-2">
        <Link
          :href="route('pricing.index')"
          class="flex h-12 items-center justify-center rounded-xl bg-forest font-semibold text-white transition-colors duration-150 hover:bg-forest-dark focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-forest/40 focus-visible:ring-offset-2"
        >
          {{ t('Back to pricing') }}
        </Link>
        <Link
          :href="route('home')"
          class="flex h-11 items-center justify-center gap-2 rounded-xl border border-warm bg-white font-semibold text-forest transition-colors duration-150 hover:bg-cream/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-forest/40 focus-visible:ring-offset-2"
        >
          <Home class="h-4 w-4" /> {{ t('Go to dashboard') }}
        </Link>
      </div>

      <p class="mt-3 text-center text-[11px] text-forest-muted">
        {{ t('Keep this reference for your records. This demo payment moved no real money.') }}
      </p>
    </div>
  </AppLayout>
</template>
