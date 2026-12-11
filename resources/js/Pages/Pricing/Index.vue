<script setup>
/** Pricing (§8.13): plan comparison, billing status and prorated checkout. */
import { computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { CalendarClock, Check, Crown, ReceiptText, ShieldCheck } from 'lucide-vue-next'
import AppLayout from '@/Layouts/AppLayout.vue'
import Toaster from '@/Components/Toaster.vue'
import { peso } from '@/lib/format'
import { t } from '@/lib/i18n'

const props = defineProps({
  trialDays: Number,
  plan: String,
  prices: Object,
  currency: String,
  subscription: Object,
  scheduledPlan: String,
  history: Array,
})

const FEATURES = {
  basic: [
    'Stock tracking + low stock alerts',
    'Sales logging (POS)',
    'Profit monitoring',
    'Utang ledger + reminders',
    'Reports & CSV/Print export',
  ],
  premium: [
    'Everything in Basic',
    'AI assistant — ask CashIko',
    'Multi-branch real-time tracking',
    'Priority support',
  ],
}

const renewalDate = computed(() => props.subscription?.ends_at || null)
const hasBilling = computed(() => Boolean(props.subscription))
const scheduled = computed(() => props.scheduledPlan)

const statusLine = computed(() => {
  if (scheduled.value) {
    return t('Downgrade to Basic scheduled for {date}. You keep Premium until then.', { date: renewalDate.value })
  }
  if (hasBilling.value) {
    return props.plan === 'premium'
      ? t('Premium renews on {date}.', { date: renewalDate.value })
      : t('Basic is active until {date}.', { date: renewalDate.value })
  }
  if (props.trialDays > 0) {
    return t('Free trial: {count} days left. Pick a plan when you are ready.', { count: props.trialDays })
  }
  return t('No active billing yet. Choose a plan to start your monthly cycle.')
})

const ctaFor = (plan) => {
  if (plan === props.plan) return hasBilling.value ? null : 'activate'
  if (plan === 'premium') return 'upgrade'
  return 'downgrade'
}

const scheduleDowngrade = () => router.post(route('billing.downgrade'))
const keepPremium = () => router.post(route('billing.cancel-downgrade'))
</script>

<template>
  <Head :title="t('Pricing')" />
  <AppLayout>
    <Toaster />
    <div class="mx-auto max-w-2xl pb-8">
      <h1 class="text-2xl font-extrabold tracking-tight text-forest-dark">{{ t('Pricing') }}</h1>
      <p class="mt-1 text-sm text-forest-muted">{{ t('Simple monthly plans. Upgrade any time — unused days are credited.') }}</p>

      <section class="mt-4 rounded-2xl border border-warm bg-white p-4 shadow-card">
        <div class="flex items-start gap-3">
          <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-cream text-forest">
            <ShieldCheck class="h-4 w-4" />
          </span>
          <div class="min-w-0 flex-1">
            <p class="text-sm font-bold capitalize text-forest-dark">
              {{ t('Current plan: {plan}', { plan: t(plan === 'premium' ? 'Premium' : 'Basic') }) }}
            </p>
            <p class="mt-0.5 text-[12px] leading-relaxed text-forest-muted">{{ statusLine }}</p>
            <button
              v-if="scheduled"
              type="button"
              class="mt-2 text-[12px] font-bold text-forest underline-offset-2 transition-colors duration-150 hover:text-forest-dark hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-forest/40"
              @click="keepPremium"
            >
              {{ t('Keep Premium instead') }}
            </button>
          </div>
          <CalendarClock class="h-4 w-4 shrink-0 text-forest-muted" />
        </div>
      </section>

      <div class="mt-4 space-y-4">
        <article
          v-for="p in ['basic', 'premium']"
          :key="p"
          class="rounded-2xl border bg-white p-5 shadow-card"
          :class="p === 'premium' ? 'border-forest/30' : 'border-warm'"
        >
          <div class="flex items-start justify-between gap-3">
            <div>
              <h2 class="flex items-center gap-1.5 text-lg font-extrabold capitalize text-forest-dark">
                {{ t(p === 'premium' ? 'Premium' : 'Basic') }}
                <Crown v-if="p === 'premium'" class="h-4 w-4 text-mango" />
              </h2>
              <div class="text-sm text-forest-muted">
                <span class="font-bold text-forest-dark">{{ peso(prices[p]) }}</span> {{ t('/ month') }}
              </div>
            </div>
            <span
              v-if="p === plan"
              class="rounded-full bg-forest px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-white"
            >{{ t('CURRENT') }}</span>
            <span
              v-else-if="p === scheduled"
              class="rounded-full border border-warm bg-cream px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-forest-muted"
            >{{ t('SCHEDULED') }}</span>
          </div>

          <ul class="mt-3 space-y-1.5 text-sm">
            <li v-for="f in FEATURES[p]" :key="f" class="flex items-start gap-2 text-forest-dark">
              <Check class="mt-0.5 h-4 w-4 shrink-0 text-emerald-600" /> {{ t(f) }}
            </li>
          </ul>

          <template v-if="ctaFor(p)">
            <Link
              v-if="ctaFor(p) !== 'downgrade'"
              :href="route('billing.checkout', p)"
              class="mt-4 flex h-12 items-center justify-center rounded-xl font-semibold transition-[filter,background-color] duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2"
              :class="p === 'premium'
                ? 'bg-mango text-white hover:brightness-105 focus-visible:ring-mango/50'
                : 'border border-forest text-forest hover:bg-cream/50 focus-visible:ring-forest/40'"
            >
              {{ ctaFor(p) === 'activate' ? t('Start monthly billing') : t('Upgrade to Premium') }}
            </Link>
            <button
              v-else
              type="button"
              class="mt-4 flex h-11 w-full items-center justify-center rounded-xl border border-warm bg-white text-sm font-semibold text-forest transition-colors duration-150 hover:bg-cream/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-forest/40 focus-visible:ring-offset-2"
              @click="scheduleDowngrade"
            >
              {{ t('Downgrade at cycle end') }}
            </button>
            <p v-if="ctaFor(p) === 'downgrade'" class="mt-1.5 text-center text-[11px] text-forest-muted">
              {{ t('You keep Premium until {date}.', { date: renewalDate }) }}
            </p>
          </template>
        </article>
      </div>

      <section v-if="history?.length" class="mt-6">
        <h2 class="flex items-center gap-1.5 text-sm font-bold text-forest-dark">
          <ReceiptText class="h-4 w-4 text-forest" /> {{ t('Payment history') }}
        </h2>
        <ul class="mt-2 divide-y divide-warm rounded-2xl border border-warm bg-white">
          <li v-for="p in history" :key="p.id" class="flex items-center justify-between gap-3 px-4 py-3">
            <div class="min-w-0">
              <p class="text-sm font-semibold capitalize text-forest-dark">{{ t(p.plan === 'premium' ? 'Premium' : 'Basic') }} · {{ p.method_label || p.method }}</p>
              <p class="text-[11px] text-forest-muted">{{ p.paid_at }} · {{ p.reference }}</p>
            </div>
            <div class="flex items-center gap-3">
              <span class="text-sm font-bold text-forest-dark">{{ peso(p.amount) }}</span>
              <Link
                :href="route('billing.receipt', p.id)"
                class="text-[11px] font-bold text-forest underline-offset-2 hover:underline"
              >{{ t('View') }}</Link>
            </div>
          </li>
        </ul>
      </section>

      <p class="mt-4 text-center text-[11px] leading-relaxed text-forest-muted">
        {{ t('Payments run through PayMongo in test mode for the demo — no real money moves.') }}
      </p>
    </div>
  </AppLayout>
</template>
