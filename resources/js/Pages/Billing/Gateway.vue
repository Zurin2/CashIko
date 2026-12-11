<script setup>
/**
 * Mock PayMongo-hosted checkout.
 *
 * Deliberately outside AppLayout: in live mode this page would be PayMongo's
 * domain. The authorize button stands in for the e-wallet / card confirmation.
 */
import { computed, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { CreditCard, Lock, Smartphone, Wallet } from 'lucide-vue-next'
import { peso } from '@/lib/format'
import { t } from '@/lib/i18n'

const props = defineProps({
  payment: Object,
  method: Object,
  mock: Boolean,
})

const busy = ref(false)
const icon = computed(() => (props.payment.method === 'card' ? CreditCard : props.payment.method === 'maya' ? Wallet : Smartphone))

const authorize = () => {
  if (busy.value) return
  busy.value = true
  router.post(route('billing.authorize', props.payment.id), {}, { onFinish: () => { busy.value = false } })
}

const cancel = () => {
  if (busy.value) return
  busy.value = true
  router.post(route('billing.cancel', props.payment.id), {}, { onFinish: () => { busy.value = false } })
}
</script>

<template>
  <Head :title="t('PayMongo Checkout')" />
  <main class="flex min-h-dvh flex-col bg-[#f6f7f9] text-slate-900">
    <header class="border-b border-slate-200 bg-white">
      <div class="mx-auto flex h-16 w-full max-w-lg items-center justify-between px-4">
        <div class="flex items-center gap-2">
          <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-[#0a2540] text-sm font-black text-white">P</span>
          <span class="text-base font-extrabold tracking-tight">paymongo</span>
        </div>
        <span class="rounded-md border border-amber-300 bg-amber-50 px-2 py-0.5 text-[10px] font-bold uppercase tracking-widest text-amber-700">
          {{ t('Test mode') }}
        </span>
      </div>
    </header>

    <div class="mx-auto w-full max-w-lg flex-1 px-4 py-8">
      <p class="text-[11px] font-bold uppercase tracking-widest text-slate-500">{{ t('Amount to pay') }}</p>
      <p class="mt-1 text-4xl font-extrabold tracking-tight">{{ peso(payment.amount) }}</p>
      <p class="mt-1 text-sm text-slate-500">
        {{ t('CashIko') }} · {{ t(payment.plan === 'premium' ? 'Premium' : 'Basic') }} ·
        {{ t('{count} days', { count: (payment.period_days || 30) + (payment.trial_days || 0) }) }}
      </p>

      <section class="mt-6 rounded-xl border border-slate-200 bg-white p-5">
        <div class="flex items-center gap-3">
          <span class="flex h-10 w-10 items-center justify-center rounded-lg bg-slate-100 text-slate-700">
            <component :is="icon" class="h-5 w-5" />
          </span>
          <div class="min-w-0 flex-1">
            <p class="text-sm font-semibold">{{ t(method?.label || payment.method) }}</p>
            <p class="text-xs text-slate-500">{{ t(method?.hint || '') }}</p>
          </div>
          <Lock class="h-4 w-4 text-slate-400" />
        </div>

        <dl class="mt-5 space-y-2 border-t border-slate-200 pt-4 text-sm">
          <div class="flex justify-between gap-4">
            <dt class="text-slate-500">{{ t('Plan price') }}</dt>
            <dd class="font-semibold">{{ peso(payment.price) }}</dd>
          </div>
          <div v-if="payment.credit > 0" class="flex justify-between gap-4">
            <dt class="text-slate-500">{{ t('Unused-time credit') }}</dt>
            <dd class="font-semibold text-emerald-700">−{{ peso(payment.credit) }}</dd>
          </div>
          <div v-if="payment.discount > 0" class="flex justify-between gap-4">
            <dt class="text-slate-500">
              {{ t('Promo discount') }}
              <span v-if="payment.promo_code" class="text-[11px] text-slate-400">{{ payment.promo_code }}</span>
            </dt>
            <dd class="font-semibold text-emerald-700">−{{ peso(payment.discount) }}</dd>
          </div>
          <div v-if="payment.trial_days > 0" class="flex justify-between gap-4">
            <dt class="text-slate-500">{{ t('Free days from promo') }}</dt>
            <dd class="font-semibold text-slate-700">+{{ payment.trial_days }} {{ t('days') }}</dd>
          </div>
          <div class="flex justify-between gap-4 border-t border-slate-200 pt-2">
            <dt class="font-bold">{{ t('Total') }}</dt>
            <dd class="font-extrabold">{{ peso(payment.amount) }}</dd>
          </div>
        </dl>

        <div class="mt-5 flex items-center justify-between gap-4 rounded-lg bg-slate-50 px-3 py-2">
          <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ t('Reference') }}</span>
          <code class="truncate text-xs font-semibold text-slate-700">{{ payment.reference }}</code>
        </div>
      </section>

      <button
        type="button"
        class="mt-5 flex h-12 w-full items-center justify-center rounded-xl bg-[#0a2540] font-semibold text-white transition-[filter,transform] duration-150 hover:brightness-110 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0a2540]/40 focus-visible:ring-offset-2 disabled:opacity-60"
        :disabled="busy"
        @click="authorize"
      >
        {{ busy ? t('Processing…') : t('Authorize payment of {amount}', { amount: peso(payment.amount) }) }}
      </button>

      <button
        type="button"
        class="mt-2 flex h-11 w-full items-center justify-center rounded-xl border border-slate-300 bg-white font-semibold text-slate-700 transition-colors duration-150 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-slate-400/50 focus-visible:ring-offset-2 disabled:opacity-60"
        :disabled="busy"
        @click="cancel"
      >
        {{ t('Cancel and go back') }}
      </button>

      <p class="mt-4 text-center text-[11px] leading-relaxed text-slate-500">
        {{ t('This is a simulated PayMongo checkout for the CashIko demo. No card, e-wallet or account is charged.') }}
      </p>
    </div>

    <footer class="border-t border-slate-200 bg-white py-4 text-center text-[11px] text-slate-400">
      {{ t('Secured by PayMongo') }} · {{ mock ? t('Mock gateway') : t('Live gateway') }}
    </footer>
  </main>
</template>
