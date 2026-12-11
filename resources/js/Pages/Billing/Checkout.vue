<script setup>
/** Checkout preview: full period price minus unused-time credit. */
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { ArrowLeft, BadgePercent, Check, CreditCard, ShieldCheck, Smartphone, Wallet, X } from 'lucide-vue-next'
import AppLayout from '@/Layouts/AppLayout.vue'
import Toaster from '@/Components/Toaster.vue'
import { peso } from '@/lib/format'
import { t } from '@/lib/i18n'

const props = defineProps({
  quote: Object,
  methods: Array,
  summary: Object,
  mock: Boolean,
  promoInput: String,
})

const method = ref(props.methods?.[0]?.code || 'gcash')
const promoCode = ref(props.promoInput || '')
const submitting = ref(false)
const errors = ref({})

const iconFor = (code) => (code === 'card' ? CreditCard : code === 'maya' ? Wallet : Smartphone)

const payLabel = computed(() => t('Pay {amount}', { amount: peso(props.quote.due) }))
const blocked = computed(() => Boolean(props.quote.is_downgrade))
const activePlanLabel = computed(() => t(props.quote.active?.plan === 'premium' ? 'Premium' : 'Basic'))
const promoError = computed(() => props.quote.promo_error || errors.value.promo)
const freeWithPromo = computed(() => props.quote.promo && props.quote.due <= 0)
const promoSummary = computed(() => {
  const promo = props.quote.promo
  if (!promo) return ''
  const parts = []
  if (promo.discount > 0) parts.push(t('{amount} off', { amount: peso(promo.discount) }))
  if (promo.trial_days > 0) parts.push(t('+{days} free days', { days: promo.trial_days }))
  return parts.join(' · ')
})

const applyPromo = () => {
  router.get(
    route('billing.checkout', props.quote.plan),
    promoCode.value.trim() ? { promo: promoCode.value.trim() } : {},
    { preserveState: true, preserveScroll: true, replace: true },
  )
}

const removePromo = () => {
  promoCode.value = ''
  router.get(route('billing.checkout', props.quote.plan), {}, { preserveState: true, preserveScroll: true, replace: true })
}

const pay = () => {
  if (blocked.value || submitting.value) return
  errors.value = {}
  submitting.value = true
  router.post(
    route('billing.pay'),
    { plan: props.quote.plan, method: method.value, promo: props.quote.promo?.code || null },
    {
      onError: (e) => { errors.value = e },
      onFinish: () => { submitting.value = false },
    },
  )
}
</script>

<template>
  <Head :title="t('Checkout')" />
  <AppLayout>
    <Toaster />
    <div class="mx-auto max-w-xl pb-10">
      <Link
        :href="route('pricing.index')"
        class="inline-flex items-center gap-1.5 text-sm font-semibold text-forest-muted transition-colors duration-150 hover:text-forest focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-forest/40 focus-visible:ring-offset-2"
      >
        <ArrowLeft class="h-4 w-4" /> {{ t('Back to pricing') }}
      </Link>

      <div class="mt-4 flex items-center justify-between gap-3">
        <div>
          <h1 class="text-2xl font-extrabold tracking-tight text-forest-dark">{{ t('Checkout') }}</h1>
          <p class="mt-1 text-sm text-forest-muted">
            {{ t('One monthly cycle. Cancel anytime before the next renewal.') }}
          </p>
        </div>
        <span class="inline-flex items-center gap-1.5 rounded-full border border-warm bg-white px-3 py-1 text-[11px] font-bold uppercase tracking-wide text-forest-muted">
          <ShieldCheck class="h-3.5 w-3.5 text-forest" /> {{ t('Secure') }}
        </span>
      </div>

      <section class="mt-5 rounded-2xl border border-warm bg-white p-5 shadow-card">
        <div class="flex items-start justify-between gap-4">
          <div>
            <p class="text-[11px] font-bold uppercase tracking-widest text-forest-muted">{{ t('Plan') }}</p>
            <h2 class="mt-1 text-lg font-extrabold capitalize text-forest-dark">{{ quote.label }}</h2>
            <p class="text-sm text-forest-muted">{{ t('{count} days', { count: quote.period_days }) }}</p>
          </div>
          <p class="text-lg font-extrabold text-forest-dark">{{ peso(quote.price) }}</p>
        </div>

        <dl class="mt-4 space-y-2.5 border-t border-warm pt-4 text-sm">
          <div class="flex items-center justify-between gap-4">
            <dt class="text-forest-muted">
              {{ quote.is_renewal ? t('Next cycle') : t('New plan') }}
            </dt>
            <dd class="font-semibold text-forest-dark">{{ peso(quote.price) }}</dd>
          </div>

          <div v-if="quote.credit > 0" class="flex items-center justify-between gap-4">
            <dt class="text-forest-muted">
              {{ t('Unused time credit') }}
              <span class="block text-[11px]">
                {{ t('{days} days left on your current plan', { days: quote.remaining_days }) }}
              </span>
            </dt>
            <dd class="font-semibold text-emerald-700">−{{ peso(quote.credit) }}</dd>
          </div>

          <div v-if="quote.discount > 0" class="flex items-center justify-between gap-4">
            <dt class="text-forest-muted">
              {{ t('Promo discount') }}
              <span class="block text-[11px]">{{ quote.promo.code }}</span>
            </dt>
            <dd class="font-semibold text-emerald-700">−{{ peso(quote.discount) }}</dd>
          </div>

          <div v-if="quote.bonus_days > 0" class="flex items-center justify-between gap-4">
            <dt class="text-forest-muted">{{ t('Free days from promo') }}</dt>
            <dd class="font-semibold text-forest">+{{ quote.bonus_days }} {{ t('days') }}</dd>
          </div>

          <div class="flex items-center justify-between gap-4 border-t border-warm pt-3">
            <dt class="font-bold text-forest-dark">{{ t('Total due today') }}</dt>
            <dd class="text-xl font-extrabold text-forest-dark">{{ peso(quote.due) }}</dd>
          </div>
        </dl>

        <p class="mt-3 rounded-xl bg-cream/60 px-3 py-2 text-[12px] leading-relaxed text-forest-muted">
          {{ t('New billing cycle: {start} to {end}.', { start: quote.starts_at, end: quote.ends_at }) }}
        </p>

        <p v-if="quote.credit > 0" class="mt-2 text-[12px] leading-relaxed text-forest-muted">
          {{ t('Your unused time on the {plan} plan is credited automatically. You are not paying twice for the same days.', { plan: activePlanLabel }) }}
        </p>
      </section>

      <section class="mt-5 rounded-2xl border border-warm bg-white p-5 shadow-card">
        <div class="flex items-center gap-2">
          <BadgePercent class="h-4 w-4 text-forest" />
          <h2 class="text-sm font-bold text-forest-dark">{{ t('Promo code') }}</h2>
        </div>

        <div v-if="!quote.promo" class="mt-2.5 flex gap-2">
          <input
            v-model="promoCode"
            type="text"
            maxlength="40"
            autocomplete="off"
            class="h-11 min-w-0 flex-1 rounded-xl border border-warm bg-white px-3 text-sm font-semibold uppercase tracking-wide text-forest-dark placeholder:font-normal placeholder:normal-case placeholder:tracking-normal placeholder:text-stone-400 focus:border-forest focus:outline-none focus:ring-1 focus:ring-forest/30"
            :placeholder="t('Enter a promo code')"
            @keyup.enter="applyPromo"
          />
          <button
            type="button"
            class="h-11 shrink-0 rounded-xl border border-forest/30 px-4 text-sm font-bold text-forest transition-colors duration-150 hover:bg-cream focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-forest/40 disabled:cursor-not-allowed disabled:opacity-50"
            :disabled="!promoCode.trim()"
            @click="applyPromo"
          >
            {{ t('Apply') }}
          </button>
        </div>

        <div v-else class="mt-2.5 flex items-center justify-between gap-3 rounded-xl bg-emerald-50/60 px-3 py-2.5 ring-1 ring-emerald-100">
          <div class="min-w-0">
            <div class="flex items-center gap-2">
              <code class="text-sm font-extrabold tracking-wide text-emerald-800">{{ quote.promo.code }}</code>
              <span class="truncate text-[11px] font-semibold text-emerald-700">{{ promoSummary }}</span>
            </div>
            <p v-if="quote.promo.label" class="truncate text-[11px] text-emerald-700/80">{{ quote.promo.label }}</p>
          </div>
          <button
            type="button"
            class="flex h-7 shrink-0 items-center gap-1 rounded-lg px-2 text-[11px] font-bold text-emerald-800 transition-colors hover:bg-emerald-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/40"
            @click="removePromo"
          >
            <X class="h-3.5 w-3.5" /> {{ t('Remove') }}
          </button>
        </div>

        <p v-if="promoError" class="mt-2 text-xs font-semibold text-red-600">{{ promoError }}</p>
      </section>

      <section class="mt-5">
        <h2 class="text-sm font-bold text-forest-dark">{{ t('Payment method') }}</h2>
        <div class="mt-2.5 grid gap-2">
          <label
            v-for="m in methods"
            :key="m.code"
            class="flex cursor-pointer items-center gap-3 rounded-2xl border bg-white px-4 py-3.5 transition-colors duration-150"
            :class="method === m.code ? 'border-forest ring-1 ring-forest/20' : 'border-warm hover:border-forest/40'"
          >
            <input v-model="method" type="radio" name="method" :value="m.code" class="sr-only" />
            <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-cream text-forest">
              <component :is="iconFor(m.code)" class="h-4 w-4" />
            </span>
            <span class="min-w-0 flex-1">
              <span class="block text-sm font-semibold text-forest-dark">{{ t(m.label) }}</span>
              <span class="block text-[12px] text-forest-muted">{{ t(m.hint) }}</span>
            </span>
            <span
              class="flex h-4 w-4 items-center justify-center rounded-full border"
              :class="method === m.code ? 'border-forest bg-forest' : 'border-warm bg-white'"
              aria-hidden="true"
            >
              <span class="h-1.5 w-1.5 rounded-full bg-white" :class="method === m.code ? '' : 'opacity-0'" />
            </span>
          </label>
        </div>
        <p v-if="errors.method" class="mt-2 text-xs font-semibold text-red-600">{{ errors.method }}</p>
      </section>

      <button
        type="button"
        class="mt-5 flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-mango font-semibold text-white transition-[filter,transform] duration-150 hover:brightness-105 active:scale-[0.99] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-mango/50 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
        :disabled="submitting || blocked"
        @click="pay"
      >
        {{ submitting ? t('Opening secure checkout…') : (freeWithPromo ? t('Activate with promo') : payLabel) }}
      </button>

      <p v-if="blocked" class="mt-2 text-center text-xs font-semibold text-red-600">
        {{ t('Downgrades are scheduled for the end of your cycle. Go back to pricing.') }}
      </p>
      <p v-else class="mt-2 text-center text-[11px] leading-relaxed text-forest-muted">
        <template v-if="mock">
          {{ t('PayMongo test mode — no real money moves.') }}
        </template>
        <template v-else>
          {{ t('You will be redirected to PayMongo to finish payment.') }}
        </template>
      </p>
    </div>
  </AppLayout>
</template>
