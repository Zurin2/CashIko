<script setup>
/** Gastos (§8.8). */
import { computed, onMounted, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { Plus, ReceiptText, Trash2, SlidersHorizontal, Pencil, Check, X } from 'lucide-vue-next'
import AppLayout from '@/Layouts/AppLayout.vue'
import EmptyState from '@/Components/EmptyState.vue'
import Sheet from '@/Components/Sheet.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import FormErrors from '@/Components/FormErrors.vue'
import Toaster from '@/Components/Toaster.vue'
import { peso, friendlyDate, todayISO } from '@/lib/format'
import { t } from '@/lib/i18n'

const props = defineProps({
  expenses: Array,
  total: Number,
  categories: Array,
  categoryList: { type: Array, default: () => [] },
  filters: Object,
})

const branchParam = ref(new URLSearchParams(window.location.search).get('branch') || 'all')
const ranges = [{ key: 'today', label: 'Today' }, { key: 'week', label: 'This week' }, { key: 'month', label: 'This month' }, { key: 'all', label: 'All' }]
const chips = computed(() => ['all', ...(props.categories || [])])

const reload = (range) =>
  router.get(route('expenses.index'), {
    range: range === 'month' ? undefined : range,
    category: props.filters.category !== 'all' ? props.filters.category : undefined,
    branch: branchParam.value,
  }, { preserveState: true, only: ['expenses', 'total', 'filters'] })

const setCategory = (c) =>
  router.get(route('expenses.index'), {
    range: props.filters.range !== 'month' ? props.filters.range : undefined,
    category: c === 'all' ? undefined : c,
    branch: branchParam.value,
  }, { preserveState: true, only: ['expenses', 'total', 'filters'] })

/* Add sheet */
const open = ref(false)

/* A fresh form every time the sheet opens — a previous expense must not linger. */
const blank = () => ({ amount: '', category: 'Restock/Supplies', custom: '', date: todayISO(), note: '' })

const form = ref(blank())
const saving = ref(false)
const errors = ref({})

const openAdd = () => {
  form.value = blank()
  errors.value = {}
  open.value = true
}

const save = () => {
  if (!Number(form.value.amount)) {
    errors.value = { amount: t('Enter the expense amount.') }
    return
  }
  if (form.value.category === 'Other' && !form.value.custom.trim()) {
    errors.value = { custom_category: t('Enter the expense type.') }
    return
  }
  errors.value = {}
  saving.value = true
  router.post(route('expenses.store'), {
    amount: Number(form.value.amount),
    category: form.value.category,
    custom_category: form.value.category === 'Other' && form.value.custom.trim() ? form.value.custom.trim() : null,
    date: form.value.date,
    note: form.value.note || null,
    branch: branchParam.value !== 'all' ? branchParam.value : null,
  }, {
    onSuccess: () => { open.value = false; saving.value = false; errors.value = {}; form.value = blank() },
    onError: (e) => { saving.value = false; errors.value = e },
  })
}

const pending = ref(null)
const runPending = () => { pending.value?.run?.(); pending.value = null }

const remove = (e) =>
  (pending.value = {
    title: t('Delete expense?'),
    message: t('Delete this expense?'),
    confirmLabel: t('Delete'),
    run: () => router.delete(route('expenses.destroy', e.id), { only: ['expenses', 'total'] }),
  })

const label = (e) => e.custom_category || e.category

/* ---- Expense categories (owner-managed, same pattern as stock terms) ---- */
const showManage = ref(false)
const draft = ref('')
const editTerm = ref(null) // { id, name }

const openManage = () => {
  editTerm.value = null
  draft.value = ''
  showManage.value = true
}

const addTerm = () => {
  const name = draft.value.trim()
  if (!name) return
  router.post(route('expense-categories.store'), { name }, {
    preserveState: true,
    preserveScroll: true,
    only: ['categories', 'categoryList'],
    onSuccess: () => (draft.value = ''),
  })
}

const saveTerm = () => {
  const name = (editTerm.value?.name || '').trim()
  if (!name) return
  router.put(route('expense-categories.update', editTerm.value.id), { name }, {
    preserveState: true,
    preserveScroll: true,
    // A rename rewrites every expense that used the old spelling.
    only: ['categories', 'categoryList', 'expenses', 'total'],
    onSuccess: () => (editTerm.value = null),
  })
}

const askDeleteTerm = (row) =>
  (pending.value = {
    title: t('Remove category?'),
    message: t('{name} will no longer be offered when adding expenses.', { name: row.name }),
    confirmLabel: t('Remove'),
    run: () =>
      router.delete(route('expense-categories.destroy', row.id), {
        preserveState: true,
        preserveScroll: true,
        only: ['categories', 'categoryList'],
      }),
  })

onMounted(() => {
  if (new URLSearchParams(window.location.search).has('new')) openAdd()
})
</script>

<template>
  <Head :title="t('Expenses')" />
  <AppLayout>
    <Toaster />
    <div class="md:max-w-3xl mx-auto">
      <header class="mb-4 flex items-center justify-between">
        <h1 class="text-xl font-bold text-forest-dark">{{ t('Expenses') }}</h1>
        <div class="flex items-center gap-2">
          <button
            class="grid h-10 w-10 place-items-center rounded-xl border border-warm bg-white text-forest-dark transition-colors duration-150 hover:bg-cream active:scale-95"
            :aria-label="t('Expense categories')"
            :title="t('Expense categories')"
            @click="openManage"
          >
            <SlidersHorizontal class="h-4 w-4" />
          </button>
          <button class="flex h-10 items-center gap-1 rounded-xl bg-forest px-4 text-sm font-semibold text-white active:scale-[0.98]" @click="openAdd">
            <Plus class="h-4 w-4" /> {{ t('Add expense') }}
          </button>
        </div>
      </header>

      <div class="mb-3 rounded-2xl border border-warm bg-white px-4 py-3 shadow-card">
        <div class="text-[11px] font-semibold uppercase tracking-wide text-forest-muted">{{ t('Total (current filter)') }}</div>
        <div class="text-peso text-2xl text-forest-dark">{{ peso(props.total) }}</div>
      </div>

      <div class="no-scrollbar mb-3 flex gap-2 overflow-x-auto">
        <button v-for="r in ranges" :key="r.key" class="chip" :class="props.filters.range === r.key ? 'chip-active' : 'chip-idle'" @click="reload(r.key)">{{ t(r.label) }}</button>
      </div>
      <div class="no-scrollbar mb-3 flex gap-2 overflow-x-auto">
        <button v-for="c in chips" :key="c" class="chip" :class="props.filters.category === c ? 'chip-active' : 'chip-idle'" @click="setCategory(c)">{{ c === 'all' ? t('All') : c }}</button>
      </div>

      <div v-if="props.expenses.length" class="divide-y divide-warm overflow-hidden rounded-2xl border border-warm bg-white shadow-card">
        <div v-for="e in props.expenses" :key="e.id" class="flex items-center justify-between gap-3 px-4 py-3">
          <div class="min-w-0">
            <div class="truncate text-sm font-bold text-forest-dark">{{ label(e) }}</div>
            <div class="text-[11px] text-forest-muted">{{ friendlyDate(e.date) }} · {{ e.category }}</div>
            <div v-if="e.note" class="truncate text-[11px] italic text-stone-500">{{ e.note }}</div>
          </div>
          <div class="flex items-center gap-2">
            <span class="text-peso text-sm text-red-600">−{{ peso(e.amount) }}</span>
            <button class="tap-target grid place-items-center text-stone-300 hover:text-red-600" @click="remove(e)" :aria-label="t('Delete')"><Trash2 class="h-4 w-4" /></button>
          </div>
        </div>
      </div>
      <EmptyState v-else :icon="ReceiptText" :title="t('No expenses yet')" :subtitle="t('Log expenses so profit stays accurate.')"> </EmptyState>
    </div>

    <Sheet :open="open" :title="t('New expense')" :action-label="saving ? t('Saving…') : t('Save expense')" :action-disabled="saving" @close="open = false; errors = {}" @submit="save">
      <FormErrors :errors="errors" />
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Amount') }}</label>
      <input class="input mb-3" inputmode="decimal" v-model="form.amount" placeholder="₱0.00" required />
      <p v-if="errors.amount" class="-mt-2 mb-3 text-[11px] font-semibold text-red-600">{{ errors.amount }}</p>
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Category') }}</label>
      <select class="input mb-3" v-model="form.category">
        <option v-for="c in props.categories" :key="c" :value="c">{{ c }}</option>
      </select>
      <input v-if="form.category === 'Other'" class="input mb-3" v-model="form.custom" :placeholder="t('Enter the expense type')" />
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Date') }}</label>
      <input class="input mb-3" type="date" v-model="form.date" />
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Note (optional)') }}</label>
      <input class="input" v-model="form.note" :placeholder="t('e.g. half-month electricity bill')" />
    </Sheet>

    <!-- Expense categories -->
    <Sheet :open="showManage" :title="t('Expense categories')" @close="showManage = false">
      <p class="mb-4 text-[11px] leading-snug text-forest-muted">
        {{ t('These are the choices offered when logging an expense. Renaming updates every expense that uses the old name.') }}
      </p>

      <div class="flex gap-2">
        <input class="input flex-1" v-model="draft" :placeholder="t('e.g. Load for helpers')" @keyup.enter="addTerm" />
        <button
          class="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-forest text-white transition active:scale-95 disabled:opacity-40"
          :disabled="!draft.trim()"
          :aria-label="t('Add')"
          @click="addTerm"
        >
          <Plus class="h-5 w-5" />
        </button>
      </div>

      <ul class="mt-2 overflow-hidden rounded-xl border border-warm bg-white">
        <li v-for="row in props.categoryList" :key="row.id" class="flex items-center gap-2 border-b border-warm/70 px-3 py-2 last:border-0">
          <template v-if="editTerm?.id === row.id">
            <input class="input !h-9 flex-1 !py-0" v-model="editTerm.name" @keyup.enter="saveTerm" />
            <button class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-forest text-white active:scale-95" :aria-label="t('Save')" @click="saveTerm">
              <Check class="h-4 w-4" />
            </button>
            <button class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-cream text-forest-dark active:scale-95" :aria-label="t('Cancel')" @click="editTerm = null">
              <X class="h-4 w-4" />
            </button>
          </template>
          <template v-else>
            <span class="min-w-0 flex-1 truncate text-sm font-semibold text-forest-dark">{{ row.name }}</span>
            <span v-if="row.used" class="shrink-0 rounded-full bg-cream px-2 py-0.5 text-[10px] font-bold text-forest-muted">
              {{ t('{count} in use', { count: row.used }) }}
            </span>
            <button
              class="grid h-9 w-9 shrink-0 place-items-center rounded-lg text-forest-muted transition-colors hover:bg-cream hover:text-forest"
              :aria-label="t('Rename')"
              @click="editTerm = { id: row.id, name: row.name }"
            >
              <Pencil class="h-4 w-4" />
            </button>
            <button
              class="grid h-9 w-9 shrink-0 place-items-center rounded-lg transition-colors disabled:opacity-25"
              :class="row.used ? 'text-stone-300' : 'text-red-500 hover:bg-red-50'"
              :disabled="row.used > 0"
              :title="row.used ? t('In use — rename it instead') : t('Remove')"
              :aria-label="t('Remove')"
              @click="askDeleteTerm(row)"
            >
              <Trash2 class="h-4 w-4" />
            </button>
          </template>
        </li>
        <li v-if="!props.categoryList.length" class="px-3 py-3 text-xs text-forest-muted">{{ t('Nothing here yet.') }}</li>
      </ul>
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
