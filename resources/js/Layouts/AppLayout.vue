<script setup>
/**
 * App shell (spec §9 AppLayout + §13 navigation map): desktop sidebar,
 * mobile bottom tabs, branch selector (premium + more than one active
 * branch), FAB on Home. Redirects to /onboarding when no business exists
 * (backed by the EnsureBusinessExists middleware in Laravel).
 *
 * Phones navigate from the bottom bar only — there is no drawer. Everything
 * secondary (expenses, reports, daily, branches, assistant, pricing,
 * settings) lives on /more, so the header stays a brand strip.
 *
 * Breakpoints: the sidebar appears at `lg` (1024px) so an iPad in portrait
 * keeps the thumb-reachable bottom tabs instead of a 240px rail in a
 * phone-width column.
 */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import { Home, ShoppingBag, Boxes, HandCoins, Menu, Plus, LogOut, Gem } from 'lucide-vue-next'
import { t } from '@/lib/i18n'

const page = usePage()
const fabOpen = ref(false)

const branches = computed(() => page.props.branches || [])
const business = computed(() => page.props.business)
const isPremium = computed(() => business.value?.plan === 'premium')
const isStaff = computed(() => page.props.auth.user?.is_staff === true)
const myBranch = computed(() =>
  branches.value.find((b) => String(b.id) === String(page.props.auth.user?.branch_id)) || null
)

/* One branch means there is nothing to switch between — no selector. Staff are
   pinned to their branch, so the selector only helps owners. */
const activeBranches = computed(() => branches.value.filter((b) => b.is_active))
const showBranchSelect = computed(() => !isStaff.value && activeBranches.value.length > 1)

/* selectedBranch: in-memory only, not persisted (spec §10). */
const branchParam = ref(new URLSearchParams(window.location.search).get('branch') || 'all')

/* A deactivated branch is gone from the list, so a stale ?branch= shows "All". */
const selectedBranch = computed(() =>
  branchParam.value === 'all' || activeBranches.value.some((b) => String(b.id) === String(branchParam.value))
    ? branchParam.value
    : 'all'
)
const url = (path, query = {}) => {
  if (showBranchSelect.value && selectedBranch.value !== 'all') {
    query = { branch: selectedBranch.value, ...query }
  }
  return route(path, query)
}

/* Remount instead of patching state: every page reads `?branch=` on setup,
   so a preserved component would keep filtering by the previous branch.
   Other filters (range, tab) ride along so switching branch keeps context. */
const onBranchChange = (e) => {
  branchParam.value = e.target.value
  const query = Object.fromEntries(new URLSearchParams(window.location.search))
  router.reload({ data: { ...query, branch: e.target.value }, preserveState: false })
}

const tabs = [
  { label: t('Home'), path: '/home', href: url('home'), icon: Home, active: computed(() => page.url === '/home') },
  { label: t('Sales'), path: '/sales', href: url('sales.index'), icon: ShoppingBag, active: computed(() => page.url.startsWith('/sales')) },
  { label: t('Stock'), path: '/stock', href: url('stock.index'), icon: Boxes, active: computed(() => page.url.startsWith('/stock')) },
  { label: t('Debts'), path: '/utang', href: url('utang.index'), icon: HandCoins, active: computed(() => page.url.startsWith('/utang')) },
  { label: t('More'), path: '/more', href: url('more'), icon: Menu, active: computed(() => page.url.startsWith('/more')) },
]

const sidebar = computed(() => {
  const items = [
    { label: t('Home'), href: url('home') },
    { label: t('Sales'), href: url('sales.index') },
    { label: t('Stock'), href: url('stock.index') },
    { label: t('Debts'), href: url('utang.index') },
    { label: t('Expenses'), href: url('expenses.index') },
    { label: t('Reports'), href: url('reports.index'), adminOnly: true },
    { label: t('Daily Summary'), href: url('daily.index'), adminOnly: true },
    { label: t('Branches'), href: url('branches.index'), premium: true, adminOnly: true },
    { label: t('Staff'), href: url('staff.index'), adminOnly: true },
    { label: t('Ask CashIko'), href: url('assistant.index'), premium: true, adminOnly: true },
    { label: t('Pricing'), href: url('pricing.index'), adminOnly: true },
    { label: t('Settings'), href: url('settings.index'), adminOnly: true },
  ]

  /* Staff only see the day-to-day screens for their own branch. */
  return items.filter((item) => !isStaff.value || !item.adminOnly)
})

/* Three core writes, plus the assistant for premium shops only. */
const fabButtons = computed(() => [
  { label: t('Add Sale'), href: url('sales.index', { new: 1 }) },
  { label: t('Add Debt'), href: url('utang.index', { new: 1 }) },
  { label: t('Add Expense'), href: url('expenses.index', { new: 1 }) },
  ...(isPremium.value && !isStaff.value ? [{ label: t('Ask CashIko'), href: url('assistant.index') }] : []),
])

const logout = () => router.post(route('logout'))

/* Active check: compare pathnames (page.url is a path; route() returns absolute URLs). */
const pathOf = (u) => {
  try {
    return new URL(u, window.location.origin).pathname
  } catch {
    return String(u).split('?')[0]
  }
}
const isActive = (href) => pathOf(page.url) === pathOf(href)
const onFabNavigation = (href) => {
  fabOpen.value = false
  router.visit(href)
}

/* FAB: Escape closes the action list. */
const onKey = (e) => {
  if (e.key === 'Escape') fabOpen.value = false
}
watch(fabOpen, (open) => {
  if (open) window.addEventListener('keydown', onKey)
  else window.removeEventListener('keydown', onKey)
})
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <div class="min-h-dvh bg-surface pb-24 lg:pb-8">
    <!-- Desktop sidebar -->
    <aside class="fixed inset-y-0 left-0 z-30 hidden w-60 flex-col border-r border-warm bg-white lg:flex">
      <div class="flex items-center gap-2.5 px-5 py-5">
        <img src="/images/cashiko-icon.svg" alt="CashIko" class="h-9 w-auto" draggable="false" />
        <div>
          <div class="font-bold leading-none text-forest-dark">CashIko</div>
          <div class="text-[11px] font-medium text-forest-muted">{{ t('Business companion') }}</div>
        </div>
      </div>

      <nav class="flex-1 space-y-0.5 overflow-y-auto px-3">
        <Link
          v-for="item in sidebar"
          :key="item.label"
          :href="item.href"
          class="flex items-center justify-between gap-2 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors duration-150"
          :class="isActive(item.href) ? 'bg-forest text-white' : 'text-forest-dark hover:bg-cream'"
        >
          <span class="flex items-center gap-2.5">
            {{ item.label }}
            <Gem v-if="item.premium && !isPremium" class="h-3.5 w-3.5 text-mango" />
          </span>
        </Link>
      </nav>

      <div class="border-t border-warm p-4">
        <div class="flex items-center gap-3">
          <div class="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-mango/15 text-sm font-bold text-mango">
            {{ (page.props.auth.user?.name || '?').slice(0, 1).toUpperCase() }}
          </div>
          <div class="min-w-0 flex-1">
            <div class="truncate text-sm font-semibold text-forest-dark">{{ page.props.auth.user?.name }}</div>
            <div class="truncate text-[11px] text-forest-muted">{{ page.props.auth.user?.email }}</div>
            <div class="mt-1.5 flex flex-wrap items-center gap-1">
              <span
                class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide"
                :class="isStaff ? 'bg-sky-100 text-sky-700' : 'bg-forest/10 text-forest'"
              >{{ isStaff ? t('Staff') : t('Owner/Admin') }}</span>
              <span v-if="isStaff && myBranch" class="truncate rounded-full bg-cream px-2 py-0.5 text-[10px] font-bold text-forest-muted">
                {{ myBranch.name }}
              </span>
            </div>
          </div>
          <button type="button" class="tap-target grid place-items-center rounded-lg text-forest-muted hover:text-red-600" :title="t('Log out')" :aria-label="t('Log out')" @click="logout">
            <LogOut class="h-4 w-4" />
          </button>
        </div>
      </div>
    </aside>

    <!-- Mobile header: brand strip + branch switch. Navigation lives in the bottom bar. -->
    <header class="sticky top-0 z-40 border-b border-warm bg-white/95 backdrop-blur lg:hidden print-hide">
      <div class="flex items-center justify-between gap-3 px-4 py-2.5">
        <Link :href="url('home')" class="flex min-w-0 items-center gap-2" :aria-label="t('Home')">
          <img src="/images/cashiko-icon.svg" alt="" class="h-7 w-auto shrink-0" draggable="false" />
          <span class="truncate text-base font-extrabold tracking-tight text-forest-dark">CashIko</span>
        </Link>
        <select
          v-if="showBranchSelect"
          class="input !h-11 w-auto max-w-[10rem] shrink-0 py-0 text-base"
          :value="selectedBranch"
          :aria-label="t('All Branches')"
          @change="onBranchChange"
        >
          <option value="all">{{ t('All Branches') }}</option>
          <option v-for="b in activeBranches" :key="b.id" :value="b.id">
            {{ b.name }}
          </option>
        </select>
      </div>
    </header>

    <main class="mx-auto max-w-[1100px] px-4 pt-4 lg:pl-64 lg:pr-8 lg:pt-8">
      <!-- Desktop branch switch: same scope control as the phone header. -->
      <div class="mb-4 hidden items-center justify-between gap-3 rounded-2xl border border-warm bg-white px-4 py-2.5 shadow-card lg:flex print-hide">
        <div class="min-w-0">
          <div class="truncate text-sm font-bold text-forest-dark">{{ business?.name }}</div>
          <div class="text-[11px] font-medium text-forest-muted">
            {{ isStaff ? t('Staff account') : t('Owner/Admin account') }}
            <template v-if="isStaff && myBranch"> · {{ myBranch.name }}</template>
          </div>
        </div>
        <select
          v-if="showBranchSelect"
          class="input !h-10 w-auto max-w-[14rem] shrink-0 py-0 text-sm"
          :value="selectedBranch"
          :aria-label="t('All Branches')"
          @change="onBranchChange"
        >
          <option value="all">{{ t('All Branches') }}</option>
          <option v-for="b in activeBranches" :key="b.id" :value="b.id">{{ b.name }}</option>
        </select>
      </div>
      <slot />
    </main>

    <!-- FAB -->
    <div v-if="page.url.split('?')[0] === '/home'" class="fixed bottom-[calc(6rem+env(safe-area-inset-bottom))] right-4 z-40 lg:right-8 print-hide">
      <div v-if="fabOpen" class="fixed inset-0 z-20" @click="fabOpen = false" />
      <div v-if="fabOpen" class="absolute bottom-16 right-0 z-30 mb-2 w-56 overflow-hidden rounded-2xl bg-white p-1 shadow-cardlg">
        <button
          v-for="b in fabButtons"
          :key="b.label"
          class="tap-target flex w-full items-center gap-2 rounded-xl px-3 text-left text-sm font-semibold text-forest-dark hover:bg-cream"
          @click="onFabNavigation(b.href)"
        >
          <Plus class="h-4 w-4 text-mango" />{{ b.label }}
        </button>
      </div>
      <button
        class="z-30 grid h-14 w-14 place-items-center rounded-full bg-mango text-white shadow-cardlg active:scale-95"
        :aria-expanded="fabOpen"
        :aria-label="t('Add')"
        @click="fabOpen = !fabOpen"
        :class="fabOpen ? 'rotate-180' : ''"
      >
        <Plus class="h-6 w-6 transition-transform duration-150" />
      </button>
    </div>

    <!-- Mobile bottom tabs -->
    <nav class="fixed bottom-0 left-0 right-0 z-30 border-t border-warm bg-white pb-[env(safe-area-inset-bottom)] lg:hidden print-hide">
      <div class="mx-auto grid h-16 max-w-md grid-cols-5">
        <Link
          v-for="tab in tabs"
          :key="tab.label"
          :href="tab.href"
          class="flex flex-col items-center justify-center gap-0.5 text-[11px] font-semibold transition-colors duration-150"
          :class="tab.active.value ? 'text-forest' : 'text-forest-muted'"
          :aria-current="tab.active.value ? 'page' : undefined"
        >
          <component :is="tab.icon" class="h-5 w-5" :stroke-width="tab.active.value ? 2.5 : 2" />
          {{ tab.label }}
        </Link>
      </div>
    </nav>
  </div>
</template>
