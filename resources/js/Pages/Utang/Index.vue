<script setup>
/**
 * Utang (§8.7): customers, ledger, payments.
 *
 * There is no SMS or email provider, so nothing pretends to send a reminder:
 * the shop copies the message or hands it to the phone's own SMS app. A
 * customer's ledger opens in a modal over the list, never on a second page.
 */
import { computed, onMounted, ref } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import { Plus, Search, Wallet, Users as UsersIcon, Copy, MessageSquareText, Trash2 } from 'lucide-vue-next'
import AppLayout from '@/Layouts/AppLayout.vue'
import EmptyState from '@/Components/EmptyState.vue'
import Sheet from '@/Components/Sheet.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import FormErrors from '@/Components/FormErrors.vue'
import BranchSelect from '@/Components/BranchSelect.vue'
import Toaster from '@/Components/Toaster.vue'
import { peso, friendlyDate, todayISO, daysFromNow } from '@/lib/format'
import { t } from '@/lib/i18n'

const props = defineProps({
  customers: Array,
  entries: Array,
  totals: Object,
  branches: Array,
  defaultDueDays: { type: Number, default: 7 },
})

const branchParam = ref(new URLSearchParams(window.location.search).get('branch') || 'all')
const search = ref('')

const STATUS = {
  'Up to date': 'text-emerald-600 bg-emerald-100',
  Overdue: 'text-red-600 bg-red-100',
  'Due soon': 'text-orange-600 bg-orange-100',
  Outstanding: 'text-sky-600 bg-sky-100',
}

const TAGS = {
  trusted: 'text-emerald-700 bg-emerald-100',
  watch: 'text-amber-600 bg-amber-100',
  none: 'text-stone-500 bg-stone-200',
}

const TAG_LABELS = { none: 'No tag', trusted: 'Trusted', watch: 'Watch' }

const filtered = computed(() =>
  props.customers.filter((c) => !search.value || c.name.toLowerCase().includes(search.value.toLowerCase()))
)

/* ---- Customer ledger (modal) ---- */
const detail = ref(null)

const history = computed(() => {
  if (!detail.value) return { rows: [], balance: 0 }
  const mine = props.entries.filter((e) => String(e.customer_id) === String(detail.value.id))

  /* chronological, newest first with running balance */
  let balance = 0
  const rows = mine
    .slice()
    .reverse()
    .map((e) => {
      balance += e.type === 'utang' ? Number(e.amount) : -Number(e.amount)
      return { ...e, running: balance }
    })
    .reverse()

  return { rows, balance: mine.reduce((a, e) => a + (e.type === 'utang' ? +e.amount : -e.amount), 0) }
})

const openDetail = (c) => {
  detail.value = c
  dueDraft.value = c.due_days ?? ''
}

const setTag = (tag) => {
  router.post(route('customers.tag', detail.value.id), { tag }, {
    preserveState: true,
    preserveScroll: true,
    only: ['customers', 'entries'],
    onSuccess: () => { detail.value = { ...detail.value, tag } },
  })
}

/* ---- Per-customer payment window (null = shop default) ---- */
const dueDraft = ref('')
const savingDue = ref(false)

const dueDaysFor = (c) => (c?.due_days || props.defaultDueDays)

const setDue = () => {
  if (savingDue.value) return
  savingDue.value = true
  const value = String(dueDraft.value).trim()
  router.post(route('customers.due', detail.value.id), { due_days: value === '' ? null : Number(value) }, {
    preserveState: true,
    preserveScroll: true,
    only: ['customers', 'entries'],
    onSuccess: () => {
      const days = value === '' ? null : Number(value)
      detail.value = { ...detail.value, due_days: days }
      savingDue.value = false
    },
    onError: () => (savingDue.value = false),
  })
}

/* ---- Add utang ---- */
const showAdd = ref(false)
const addForm = ref({})
const savingU = ref(false)
const addErrors = ref({})

const openAdd = () => {
  addForm.value = {
    mode: 'existing', customer_id: null, new_name: '', new_phone: '', new_tag: 'none',
    new_due_days: '', amount: '', due_date: daysFromNow(props.defaultDueDays), branch_id: null, note: '',
  }
  addErrors.value = {}
  showAdd.value = true
}

/* Picking an existing customer applies their own payment window. */
const onExistingCustomer = () => {
  const c = props.customers.find((row) => String(row.id) === String(addForm.value.customer_id))
  addForm.value.due_date = daysFromNow(dueDaysFor(c))
}

const saveUtang = () => {
  const f = addForm.value
  const errs = {}
  if (!Number(f.amount)) errs.amount = t('Enter the utang amount.')
  if (f.mode === 'existing' && !f.customer_id) errs.customer_id = t('Choose a customer.')
  if (f.mode === 'new' && !f.new_name.trim()) errs.new_name = t('Enter the customer name.')
  if (Object.keys(errs).length) {
    addErrors.value = errs
    return
  }
  addErrors.value = {}
  savingU.value = true
  router.post(route('utang.store'), {
    customer_id: f.mode === 'existing' ? f.customer_id : null,
    new_customer: f.mode === 'new'
      ? { name: f.new_name, phone: f.new_phone || null, tag: f.new_tag, due_days: f.new_due_days === '' ? null : Number(f.new_due_days) }
      : null,
    amount: Number(f.amount),
    due_date: f.due_date || null,
    branch_id: f.branch_id || null,
    note: f.note || null,
    branch: branchParam.value !== 'all' ? branchParam.value : null,
  }, {
    onSuccess: () => { showAdd.value = false; savingU.value = false },
    onError: (e) => { savingU.value = false; addErrors.value = e },
  })
}

/* ---- Payment (own entry point: pick the customer, then pay) ---- */
const showPay = ref(false)
const payForm = ref({})
const savingP = ref(false)
const payErrors = ref({})

const payable = computed(() => props.customers.filter((c) => c.balance > 0))

const payCustomer = computed(() =>
  props.customers.find((c) => String(c.id) === String(payForm.value.customer_id)) || null
)

const payRemaining = computed(() => {
  const bal = Number(payCustomer.value?.balance || 0)
  return Math.round((bal - Number(payForm.value.amount || 0)) * 100) / 100
})

const openPay = (c = null) => {
  payForm.value = { customer_id: c?.id ?? null, amount: '', date: todayISO(), note: '' }
  payErrors.value = {}
  showPay.value = true
}

const savePayment = () => {
  const errs = {}
  if (!payForm.value.customer_id) errs.customer_id = t('Choose a customer.')
  if (!Number(payForm.value.amount)) errs.amount = t('Enter the payment amount.')
  if (Object.keys(errs).length) {
    payErrors.value = errs
    return
  }
  payErrors.value = {}
  savingP.value = true
  router.post(route('utang.payment'), {
    ...payForm.value,
    amount: Number(payForm.value.amount),
    branch: branchParam.value !== 'all' ? branchParam.value : null,
  }, {
    onSuccess: () => { showPay.value = false; savingP.value = false },
    onError: (e) => { savingP.value = false; payErrors.value = e },
  })
}

/* ---- Reminder text: copy it, or hand it to the phone's SMS app ---- */
const reminderBody = (c) => {
  const values = {
    name: c.name,
    amount: peso(c.balance),
    business: usePage().props.business.name,
    date: c.oldest_due ? friendlyDate(c.oldest_due) : t('no due date'),
  }

  return t('Hi {name}, a friendly reminder that you have an outstanding balance of {amount} at {business}, due {date}. Thank you!', values)
}

const copied = ref(false)

const copyReminder = async (c) => {
  try {
    await navigator.clipboard.writeText(reminderBody(c))
    copied.value = true
    setTimeout(() => (copied.value = false), 2000)
  } catch {
    copied.value = false
  }
}

const sms = (c) => {
  window.location.href = `sms:${c.phone || ''}?body=${encodeURIComponent(reminderBody(c))}`
}

/* ---- Void one ledger row ---- */
const pending = ref(null)
const runPending = () => {
  const job = pending.value?.run
  pending.value = null
  job?.()
}

const askVoid = (e) =>
  (pending.value = {
    title: e.type === 'utang' ? t('Void this utang?') : t('Void this payment?'),
    message: t('{amount} on {date} will be removed from the ledger. This cannot be undone.', {
      amount: peso(e.amount),
      date: friendlyDate(e.date),
    }),
    confirmLabel: t('Void'),
    run: () => router.post(route('utang.void', e.id), {}, {
      preserveState: true,
      preserveScroll: true,
      only: ['customers', 'entries', 'totals'],
    }),
  })

onMounted(() => {
  const q = new URLSearchParams(window.location.search)
  if (q.has('new')) openAdd()
})
</script>

<template>
  <Head :title="t('Utang ledger')" />
  <AppLayout>
    <Toaster />
    <div class="md:max-w-3xl mx-auto">
      <h1 class="mb-3 text-xl font-bold text-forest-dark">{{ t('Utang ledger') }}</h1>

      <!-- two jobs, two buttons -->
      <div class="mb-4 grid grid-cols-2 gap-2">
        <button class="flex h-11 items-center justify-center gap-1.5 rounded-xl bg-forest text-sm font-semibold text-white active:scale-[0.98]" @click="openAdd">
          <Plus class="h-4 w-4" /> {{ t('Add utang') }}
        </button>
        <button class="flex h-11 items-center justify-center gap-1.5 rounded-xl bg-emerald-600 text-sm font-semibold text-white active:scale-[0.98]" @click="openPay()">
          <Wallet class="h-4 w-4" /> {{ t('Record payment') }}
        </button>
      </div>

      <section class="mb-4 grid grid-cols-2 gap-3">
        <div class="rounded-2xl border border-orange-200 bg-orange-50 p-4">
          <div class="text-[11px] font-bold uppercase tracking-wide text-orange-700">{{ t('Total outstanding') }}</div>
          <div class="text-peso text-xl text-orange-600">{{ peso(props.totals.outstanding) }}</div>
        </div>
        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-4">
          <div class="text-[11px] font-bold uppercase tracking-wide text-emerald-700">{{ t('Collected this month') }}</div>
          <div class="text-peso text-xl text-emerald-600">{{ peso(props.totals.collected_this_month) }}</div>
        </div>
      </section>

      <div class="relative mb-3">
        <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400" />
        <input class="input pl-9" :placeholder="t('Search customers…')" v-model="search" />
      </div>

      <div v-if="filtered.length" class="divide-y divide-warm overflow-hidden rounded-2xl border border-warm bg-white shadow-card">
        <button v-for="c in filtered" :key="c.id" class="flex w-full items-start gap-3 px-4 py-3 text-left transition-colors hover:bg-cream" @click="openDetail(c)">
          <span class="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-cream font-bold text-forest">{{ c.name.slice(0, 1) }}</span>
          <span class="min-w-0 flex-1">
            <!-- name gets the whole width minus the amount; two lines instead of an ellipsis -->
            <span class="flex items-start justify-between gap-2">
              <span class="min-w-0 text-sm font-bold leading-snug text-forest-dark line-clamp-2">{{ c.name }}</span>
              <span class="shrink-0 text-peso text-sm" :class="c.balance > 0 ? 'text-orange-600' : 'text-emerald-600'">{{ peso(c.balance) }}</span>
            </span>
            <span class="mt-1.5 flex flex-wrap items-center gap-1">
              <span class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide" :class="STATUS[c.status.label]">{{ t(c.status.label) }}</span>
              <span class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide" :class="TAGS[c.tag]">{{ t(TAG_LABELS[c.tag] || 'No tag') }}</span>
            </span>
            <span class="mt-1 block truncate text-[11px] text-forest-muted">
              {{ c.phone || t('no phone') }} · {{ t('due') }} {{ c.oldest_due ? friendlyDate(c.oldest_due) : '—' }}
            </span>
          </span>
        </button>
      </div>
      <EmptyState v-else :icon="UsersIcon" :title="t('No customers')" :subtitle="t('Add a customer when someone takes utang on credit.')" />
    </div>

    <!-- Customer ledger (modal over the list) -->
    <Sheet :open="!!detail" :title="detail?.name || ''" @close="detail = null">
      <div class="rounded-2xl bg-forest px-4 py-4 text-white">
        <div class="text-xs font-semibold opacity-80">{{ t('Current balance') }}</div>
        <div class="text-peso text-3xl">{{ peso(history.balance) }}</div>
      </div>

      <div class="mt-3 flex gap-2">
        <button class="flex h-11 flex-1 items-center justify-center gap-1.5 rounded-xl bg-emerald-600 text-sm font-semibold text-white active:scale-[0.98]" @click="openPay(detail)">
          <Wallet class="h-4 w-4" /> {{ t('Record payment') }}
        </button>
        <button class="flex h-11 flex-1 items-center justify-center gap-1.5 rounded-xl bg-cream text-sm font-bold text-forest-dark hover:bg-warm active:scale-[0.98]" @click="copyReminder(detail)">
          <Copy class="h-4 w-4" /> {{ copied ? t('Copied') : t('Copy reminder') }}
        </button>
        <button v-if="detail?.phone" class="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-orange-100 text-orange-600 active:scale-95" :aria-label="t('Text')" :title="t('Text')" @click="sms(detail)">
          <MessageSquareText class="h-4 w-4" />
        </button>
      </div>

      <!-- tags: always visible, always settable -->
      <div class="mt-4">
        <div class="mb-1.5 text-xs font-semibold text-forest-muted">{{ t('Customer tag') }}</div>
        <div class="flex overflow-hidden rounded-xl border border-warm bg-white text-xs font-bold">
          <button
            v-for="tag in ['none', 'trusted', 'watch']"
            :key="tag"
            class="flex-1 py-2.5 transition-colors first:rounded-l-xl last:rounded-r-xl"
            :class="detail?.tag === tag ? TAGS[tag] : 'text-stone-400 hover:bg-cream'"
            @click="setTag(tag)"
          >{{ t(TAG_LABELS[tag]) }}</button>
        </div>
      </div>

      <!-- per-customer payment window: leave blank to follow the shop default -->
      <div class="mt-4">
        <div class="mb-1.5 text-xs font-semibold text-forest-muted">{{ t('Payment window (days)') }}</div>
        <div class="flex gap-2">
          <input
            class="input !h-10 flex-1 !py-0"
            inputmode="numeric"
            v-model="dueDraft"
            :placeholder="t('Shop default ({days} days)', { days: props.defaultDueDays })"
            @keyup.enter="setDue"
          />
          <button class="h-10 shrink-0 rounded-xl bg-forest px-4 text-xs font-bold text-white active:scale-95 disabled:opacity-40" :disabled="savingDue" @click="setDue">
            {{ savingDue ? t('Saving…') : t('Save') }}
          </button>
        </div>
        <p class="mt-1 text-[11px] text-forest-muted">
          {{ detail?.due_days
            ? t('New utang for {name} is due in {days} days.', { name: detail.name, days: detail.due_days })
            : t('{name} follows the shop default: due in {days} days.', { name: detail?.name, days: props.defaultDueDays }) }}
        </p>
      </div>

      <h3 class="mb-2 mt-5 text-sm font-bold text-forest-dark">{{ t('History') }} <span class="text-xs font-medium text-forest-muted">({{ t('newest first') }})</span></h3>
      <div class="overflow-hidden rounded-2xl border border-warm bg-white shadow-card">
        <div v-for="e in history.rows" :key="e.id" class="flex items-start gap-2 border-b border-warm/60 px-3 py-3 last:border-0">
          <span class="mt-0.5 grid h-7 w-7 shrink-0 place-items-center rounded-full text-[11px]" :class="e.type === 'utang' ? 'bg-orange-100 text-orange-600' : 'bg-emerald-100 text-emerald-600'">
            {{ e.type === 'utang' ? '↑' : '↓' }}
          </span>
          <div class="min-w-0 flex-1">
            <div class="text-sm font-semibold text-forest-dark">{{ e.type === 'utang' ? t('Utang') : t('Payment') }}</div>
            <div class="text-[11px] text-forest-muted">
              {{ friendlyDate(e.date) }}
              <template v-if="e.due_date"> · {{ t('due') }} {{ friendlyDate(e.due_date) }}</template>
              <template v-if="e.branch_name"> · {{ e.branch_name }}</template>
            </div>
            <div v-if="e.note" class="text-[11px] italic text-stone-500">{{ e.note }}</div>
          </div>
          <div class="shrink-0 text-right">
            <div class="text-peso text-sm" :class="e.type === 'utang' ? 'text-orange-600' : 'text-emerald-600'">
              {{ e.type === 'utang' ? '+' : '−' }}{{ peso(e.amount) }}
            </div>
            <div class="text-[10px] text-stone-400">{{ t('bal') }} {{ peso(e.running) }}</div>
          </div>
          <button
            class="grid h-8 w-8 shrink-0 place-items-center rounded-lg transition-colors"
            :class="e.from_sale ? 'text-stone-200' : 'text-stone-400 hover:bg-red-50 hover:text-red-600'"
            :disabled="e.from_sale"
            :title="e.from_sale ? t('From a sale — void the sale instead') : t('Void')"
            :aria-label="t('Void')"
            @click="askVoid(e)"
          >
            <Trash2 class="h-3.5 w-3.5" />
          </button>
        </div>
        <p v-if="!history.rows.length" class="px-4 py-6 text-center text-sm text-forest-muted">{{ t('No history yet.') }}</p>
      </div>
    </Sheet>

    <!-- Add utang -->
    <Sheet :open="showAdd" :title="t('New utang')" :action-label="t('Save utang')" :action-disabled="savingU" @close="showAdd = false" @submit="saveUtang">
      <FormErrors :errors="addErrors" />
      <div class="mb-3 grid grid-cols-2 gap-2 text-xs font-bold">
        <button :class="addForm.mode === 'existing' ? 'chip-active' : 'chip-idle'" class="chip justify-center py-2" @click="addForm.mode = 'existing'">{{ t('Existing customer') }}</button>
        <button :class="addForm.mode === 'new' ? 'chip-active' : 'chip-idle'" class="chip justify-center py-2" @click="addForm.mode = 'new'">{{ t('New customer') }}</button>
      </div>

      <template v-if="addForm.mode === 'existing'">
        <select class="input mb-2" v-model="addForm.customer_id" :class="addErrors.customer_id ? 'border-red-400' : ''" @change="onExistingCustomer">
          <option :value="null" disabled>{{ t('Choose a customer') }}</option>
          <option v-for="c in props.customers" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>
        <p v-if="addErrors.customer_id" class="-mt-1 mb-2 text-[11px] font-semibold text-red-600">{{ addErrors.customer_id }}</p>
      </template>
      <template v-else>
        <input class="input mb-2" v-model="addForm.new_name" :placeholder="t('Customer name')" />
        <p v-if="addErrors.new_name" class="-mt-1 mb-2 text-[11px] font-semibold text-red-600">{{ addErrors.new_name }}</p>
        <input class="input mb-2" v-model="addForm.new_phone" inputmode="tel" :placeholder="t('Phone (optional)')" />
        <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Payment window (days)') }}</label>
        <input class="input mb-2" inputmode="numeric" v-model="addForm.new_due_days" :placeholder="t('Shop default ({days} days)', { days: props.defaultDueDays })" />
        <div class="mb-2 flex overflow-hidden rounded-xl border border-warm bg-white text-xs font-bold">
          <button
            v-for="tag in ['none', 'trusted', 'watch']"
            :key="tag"
            class="flex-1 py-2.5 transition-colors first:rounded-l-xl last:rounded-r-xl"
            :class="addForm.new_tag === tag ? TAGS[tag] : 'text-stone-400 hover:bg-cream'"
            @click="addForm.new_tag = tag"
          >{{ t(TAG_LABELS[tag]) }}</button>
        </div>
      </template>

      <BranchSelect v-model="addForm.branch_id" class="mb-2" :label="t('Branch (optional)')" />
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Amount') }}</label>
      <input class="input mb-2" inputmode="decimal" v-model="addForm.amount" placeholder="₱0.00" required />
      <p v-if="addErrors.amount" class="-mt-1 mb-2 text-[11px] font-semibold text-red-600">{{ addErrors.amount }}</p>
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Due date') }}</label>
      <input class="input mb-1" type="date" v-model="addForm.due_date" :min="todayISO()" />
      <p class="mb-2 text-[11px] text-forest-muted">
        {{ t('Prefilled from the customer’s payment window. You can change it for this utang.') }}
      </p>
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Note (optional)') }}</label>
      <input class="input" v-model="addForm.note" :placeholder="t('e.g. ice + rice + 2 Coke')" />
    </Sheet>

    <!-- Record payment: choose the customer here, then the amount -->
    <Sheet :open="showPay" :title="t('Record payment')" :action-label="t('Save payment')" :action-disabled="savingP" @close="showPay = false" @submit="savePayment">
      <FormErrors :errors="payErrors" />

      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Customer') }}</label>
      <select class="input mb-2" v-model="payForm.customer_id" :class="payErrors.customer_id ? 'border-red-400' : ''">
        <option :value="null" disabled>{{ t('Choose a customer') }}</option>
        <option v-for="c in payable" :key="c.id" :value="c.id">{{ c.name }} — {{ peso(c.balance) }}</option>
      </select>
      <p v-if="payErrors.customer_id" class="-mt-1 mb-2 text-[11px] font-semibold text-red-600">{{ payErrors.customer_id }}</p>
      <p v-if="!payable.length" class="mb-2 text-[11px] text-forest-muted">{{ t('Nobody owes anything right now.') }}</p>

      <div class="mb-1 flex items-baseline justify-between">
        <label class="block text-xs font-semibold text-forest-muted">{{ t('Amount') }}</label>
        <button v-if="payCustomer" class="text-[11px] font-bold text-forest underline-offset-2 hover:underline" @click="payForm.amount = String(payCustomer.balance)">
          {{ t('Pay full {amount}', { amount: peso(payCustomer.balance) }) }}
        </button>
      </div>
      <input class="input mb-2" inputmode="decimal" v-model="payForm.amount" placeholder="₱0.00" />
      <p v-if="payErrors.amount" class="-mt-1 mb-2 text-[11px] font-semibold text-red-600">{{ payErrors.amount }}</p>

      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Date') }}</label>
      <input class="input mb-2" type="date" v-model="payForm.date" :max="todayISO()" />
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Note (optional)') }}</label>
      <input class="input" v-model="payForm.note" :placeholder="t('e.g. partial payment')" />

      <div v-if="payCustomer" class="mt-3 rounded-xl bg-forest/5 p-3 text-xs font-medium text-forest-muted">
        {{ t('Utang:') }} <b class="text-forest-dark">{{ peso(payCustomer.balance) }}</b>
        · {{ t('After this:') }}
        <b :class="payRemaining < 0 ? 'text-red-600' : 'text-forest-dark'">{{ peso(payRemaining) }}</b>
      </div>
    </Sheet>

    <ConfirmDialog
      :open="!!pending"
      :title="pending?.title"
      :message="pending?.message"
      :confirm-label="pending?.confirmLabel"
      @confirm="runPending"
      @cancel="pending = null"
    />
  </AppLayout>
</template>
