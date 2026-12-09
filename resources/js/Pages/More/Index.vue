<script setup>
/**
 * More (§8.15). Phones navigate from the bottom bar only, so this is the
 * full map of everything the five tabs do not carry.
 *
 * Deliberately sparse: two groups, one line per destination, no hint copy.
 * Everything here is a place to go, so the page should read as a list of
 * doors, not as a dashboard.
 */
import { computed, ref } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import {
  ReceiptText, BarChart3, CalendarDays, Building2, Sparkles,
  CreditCard, Settings as SettingsIcon, LogOut, ChevronRight, ArrowLeft, Gem, ShieldCheck,
} from 'lucide-vue-next'
import { t } from '@/lib/i18n'

const page = usePage()
const business = computed(() => page.props.business)
const isPremium = computed(() => business.value?.plan === 'premium')
const isStaff = computed(() => page.props.auth.user?.is_staff === true)
const initial = computed(() => (page.props.auth.user?.name || '?').slice(0, 1).toUpperCase())
const loggingOut = ref(false)

const groups = computed(() => [
  {
    title: 'Money',
    items: [
      { label: 'Expenses', href: route('expenses.index'), icon: ReceiptText },
      { label: 'Reports', href: route('reports.index'), icon: BarChart3, adminOnly: true },
      { label: 'Daily Summary', href: route('daily.index'), icon: CalendarDays, adminOnly: true },
    ],
  },
  {
    title: 'Business',
    items: [
      { label: 'Branches', href: route('branches.index'), icon: Building2, premium: true, adminOnly: true },
      { label: 'Staff', href: route('staff.index'), icon: ShieldCheck, adminOnly: true },
      { label: 'Ask CashIko', href: route('assistant.index'), icon: Sparkles, premium: true, adminOnly: true },
      { label: 'Pricing / Upgrade', href: route('pricing.index'), icon: CreditCard, adminOnly: true },
      { label: 'Settings', href: route('settings.index'), icon: SettingsIcon, adminOnly: true },
    ],
  },
]
  .map((g) => ({ ...g, items: g.items.filter((item) => !isStaff.value || !item.adminOnly) }))
  .filter((g) => g.items.length))

/* One running index so the stagger reads top to bottom across groups. */
const order = computed(() => {
  let n = 0

  return groups.value.map((g) => ({ ...g, items: g.items.map((item) => ({ ...item, i: n++ })) }))
})
const totalItems = computed(() => order.value.reduce((sum, g) => sum + g.items.length, 0))

const logout = () =>
  router.post(route('logout'), undefined, { onFinish: () => (loggingOut.value = false) })
</script>

<template>
  <Head :title="t('More')" />
  <AppLayout>
    <div class="mx-auto max-w-2xl pb-10">
      <!-- title row: the way back out, and where you are -->
      <div class="mb-5 flex items-center gap-2">
        <Link
          :href="route('home')"
          class="tap-target -ml-2 grid place-items-center rounded-xl text-forest-dark transition-colors duration-150 hover:bg-white active:scale-95 lg:hidden"
          :aria-label="t('Back')"
        >
          <ArrowLeft class="h-5 w-5" />
        </Link>
        <h1 class="text-xl font-extrabold tracking-tight text-forest-deep">{{ t('More') }}</h1>
      </div>

      <!-- who you are signed in as: one quiet strip, not a banner -->
      <section class="rise flex items-center gap-3 rounded-2xl border border-warm bg-white px-4 py-3 shadow-card">
        <span class="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-forest/10 text-sm font-extrabold text-forest">{{ initial }}</span>
        <span class="min-w-0 flex-1">
          <span class="block truncate text-sm font-bold text-forest-dark">{{ business?.name }}</span>
          <span class="block truncate text-[11px] text-forest-muted">{{ business?.type }} · {{ business?.location }}</span>
        </span>
        <span
          class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wide"
          :class="isPremium ? 'bg-mango/15 text-mango' : 'bg-stone-100 text-stone-500'"
        >
          {{ isPremium ? t('PREMIUM') : t('BASIC') }}
        </span>
      </section>

      <!-- grouped destinations -->
      <section v-for="group in order" :key="group.title" class="mt-7">
        <h2 class="mb-2 px-1 text-[11px] font-bold uppercase tracking-wider text-forest-muted">{{ t(group.title) }}</h2>
        <div class="overflow-hidden rounded-2xl border border-warm bg-white shadow-card">
          <Link
            v-for="(item, idx) in group.items"
            :key="item.label"
            :href="item.href"
            class="rise group flex items-center gap-3 px-4 py-3 transition-colors duration-150 hover:bg-cream active:bg-cream focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-forest/40"
            :class="idx > 0 && 'border-t border-warm/70'"
            :style="{ '--i': item.i + 1 }"
          >
            <span class="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-forest/10 text-forest transition-transform duration-150 group-hover:scale-105 group-active:scale-95">
              <component :is="item.icon" class="h-4 w-4" />
            </span>
            <span class="flex min-w-0 flex-1 items-center gap-1.5">
              <span class="truncate text-[15px] font-bold text-forest-dark">{{ t(item.label) }}</span>
              <Gem v-if="item.premium && !isPremium" class="h-3.5 w-3.5 shrink-0 text-mango" :aria-label="t('PREMIUM')" />
            </span>
            <ChevronRight class="h-4 w-4 shrink-0 text-stone-300 transition-transform duration-150 group-hover:translate-x-0.5 group-hover:text-forest-muted" aria-hidden="true" />
          </Link>
        </div>
      </section>

      <button
        class="rise mt-8 flex w-full items-center justify-center gap-2 rounded-xl py-3 text-sm font-bold text-red-600 transition-colors duration-150 hover:bg-red-50 active:scale-[0.99] disabled:opacity-40"
        :style="{ '--i': totalItems + 1 }"
        :disabled="loggingOut"
        @click="loggingOut = true; logout()"
      >
        <LogOut class="h-4 w-4" /> {{ loggingOut ? t('Logging out…') : t('Log out') }}
      </button>
    </div>
  </AppLayout>
</template>
