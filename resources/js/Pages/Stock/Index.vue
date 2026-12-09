<script setup>
/**
 * Stock (§8.6): search, chips, product cards, product form, restock sheet,
 * plus the owner-managed category/unit lists.
 *
 * Categories and units are vocabulary, not enums: the page reads them from
 * `stock_options`, the product form picks from them, and typing a new one
 * inline adds it to the list. Every destructive action asks in a modal.
 */
import { computed, onMounted, ref } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import {
  Plus, Boxes, Search, Pencil, Trash2, Camera, X as XMark,
  SlidersHorizontal, Check, PackagePlus,
} from 'lucide-vue-next'
import AppLayout from '@/Layouts/AppLayout.vue'
import EmptyState from '@/Components/EmptyState.vue'
import Sheet from '@/Components/Sheet.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import FormErrors from '@/Components/FormErrors.vue'
import BranchSelect from '@/Components/BranchSelect.vue'
import Toaster from '@/Components/Toaster.vue'
import { peso } from '@/lib/format'
import { t } from '@/lib/i18n'

const props = defineProps({
  products: Array,
  categories: { type: Array, default: () => [] },
  units: { type: Array, default: () => [] },
  filters: Object,
})

const branchParam = ref(new URLSearchParams(window.location.search).get('branch') || 'all')

/* Sentinel for the "type a new one" option in the product form. */
const NEW = '__new__'

const statusChips = [
  { key: 'all', label: t('All') },
  { key: 'low', label: t('Low stock') },
  { key: 'out', label: t('Out of stock') },
  { key: 'dead', label: t('Dead stock') },
]

const search = ref(props.filters.search)
const status = ref(props.filters.status)
const category = ref(props.filters.category)
let searchTimer = null

const reload = (extra = {}) =>
  router.get(
    route('stock.index'),
    {
      search: search.value || undefined,
      status: status.value === 'all' ? undefined : status.value,
      category: category.value === 'all' ? undefined : category.value,
      branch: branchParam.value,
      ...extra,
    },
    { preserveState: true, only: ['products', 'categories', 'units', 'filters'] }
  )

const onSearch = () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => reload(), 250)
}

/* Product form state */
const showProductForm = ref(false)
const editing = ref(null)
const form = ref({})
const savingProduct = ref(false)
const productErrors = ref({})

const firstCategory = () => props.categories?.[0]?.name || 'Other'
const firstUnit = () => props.units?.[0]?.name || 'pcs'

/* A legacy value that is missing from the list still has to be selectable. */
const categoryOptions = computed(() => {
  const names = props.categories.map((c) => c.name)
  const current = form.value.category
  return current && current !== NEW && !names.includes(current) ? [...names, current] : names
})

const unitOptions = computed(() => {
  const names = props.units.map((u) => u.name)
  const current = form.value.unit
  return current && current !== NEW && !names.includes(current) ? [...names, current] : names
})

const effectiveCategory = computed(() =>
  form.value.category === NEW ? form.value.customCategory.trim() : form.value.category
)

const effectiveUnit = computed(() =>
  form.value.unit === NEW ? form.value.customUnit.trim() : form.value.unit
)

const openProductForm = (p = null) => {
  editing.value = p
  productErrors.value = {}
  form.value = p
    ? {
        name: p.name, category: p.category || firstCategory(), unit: p.unit || firstUnit(),
        quantity: p.quantity, cost_price: p.cost_price, selling_price: p.selling_price,
        low_stock_threshold: p.low_stock_threshold, branch_id: p.branch_id,
        photo_path: null, expiration_date: p.expiration_date || '',
        customCategory: '', customUnit: '', photoPreview: p.photo_url,
      }
    : {
        name: '', category: firstCategory(), unit: firstUnit(), quantity: 0, cost_price: '',
        selling_price: '', low_stock_threshold: usePage().props.business?.low_stock_threshold ?? 5,
        branch_id: null, photo_path: null, expiration_date: '',
        customCategory: '', customUnit: '', photoPreview: null,
      }
  showProductForm.value = true
}

const uploadPhoto = async (e) => {
  const file = e.target.files?.[0]
  if (!file) return
  const fd = new FormData()
  fd.append('photo', file)
  const res = await fetch(route('photos.store'), {
    method: 'POST',
    headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content, Accept: 'application/json' },
    body: fd,
  })
  const data = await res.json()
  if (data.photo_path) {
    form.value.photo_path = data.photo_path
    form.value.photoPreview = URL.createObjectURL(file)
  }
}

const removePhoto = () => (form.value.photo_path = null)

const saveProduct = () => {
  const errs = {}
  if (!form.value.name.trim()) errs.name = t('Enter the product name.')
  if (form.value.selling_price === '') errs.selling_price = t('Enter the price.')
  if (form.value.category === NEW && !form.value.customCategory.trim()) errs.category = t('Type a custom category.')
  if (form.value.unit === NEW && !form.value.customUnit.trim()) errs.unit = t('Type a custom unit.')
  if (Object.keys(errs).length) {
    productErrors.value = errs
    return
  }
  productErrors.value = {}
  savingProduct.value = true
  const payload = {
    name: form.value.name,
    category: effectiveCategory.value || null,
    unit: effectiveUnit.value,
    cost_price: Number(form.value.cost_price),
    selling_price: Number(form.value.selling_price),
    low_stock_threshold: form.value.low_stock_threshold,
    branch_id: form.value.branch_id || null,
    branch: branchParam.value !== 'all' ? branchParam.value : null,
    photo_path: form.value.photo_path || null,
    expiration_date: form.value.expiration_date || null,
    ...((editing.value ? {} : { quantity: Number(form.value.quantity) || 0 })),
  }
  const url = editing.value ? route('products.update', editing.value.id) : route('products.store')
  router.post(url, payload, {
    onSuccess: () => { showProductForm.value = false; savingProduct.value = false },
    onError: (e) => { savingProduct.value = false; productErrors.value = e },
  })
}

/* Restock sheet (§7.6) */
const showRestock = ref(false)
const restockTarget = ref(null)
const restockForm = ref({ quantity: '', cost_price: '', supplier: '' })
const savingRestock = ref(false)
const restockErrors = ref({})

const restockFirst = computed(() => props.products?.[0])

const openRestock = (p) => {
  restockTarget.value = p || restockFirst.value
  restockForm.value = { quantity: '', cost_price: p?.cost_price ?? '', supplier: '' }
  restockErrors.value = {}
  showRestock.value = true
}

const newStock = computed(() =>
  Number(restockTarget.value?.quantity || 0) + Number(restockForm.value.quantity || 0)
)

const saveRestock = () => {
  const errs = {}
  if (!Number(restockForm.value.quantity)) errs.quantity = t('Enter the quantity to add.')
  if (restockForm.value.cost_price === '') errs.cost_price = t('Enter the new cost price.')
  if (Object.keys(errs).length) {
    restockErrors.value = errs
    return
  }
  restockErrors.value = {}
  savingRestock.value = true
  router.post(route('products.restock', restockTarget.value.id), {
    quantity: Number(restockForm.value.quantity),
    cost_price: Number(restockForm.value.cost_price),
    supplier: restockForm.value.supplier || null,
  }, {
    preserveState: true,
    only: ['products', 'categories', 'units', 'filters'],
    onSuccess: () => { showRestock.value = false; savingRestock.value = false },
    onError: (e) => { savingRestock.value = false; restockErrors.value = e },
  })
}

/* Bulk restock: one sheet, many products at once. */
const showBulk = ref(false)
const bulkSupplier = ref('')
const bulkRows = ref([])
const savingBulk = ref(false)
const bulkErrors = ref({})

const openBulk = () => {
  bulkSupplier.value = ''
  bulkErrors.value = {}
  bulkRows.value = (props.products || []).map((p) => ({
    id: p.id,
    name: p.name,
    unit: p.unit,
    quantity: p.quantity,
    cost_price: p.cost_price,
    add: '',
    new_cost: p.cost_price,
  }))
  showBulk.value = true
}

const bulkLines = computed(() => bulkRows.value.filter((r) => Number(r.add) > 0))

const bulkTotal = computed(() =>
  bulkLines.value.reduce((sum, r) => sum + Number(r.add) * Number(r.new_cost || 0), 0)
)

const saveBulk = () => {
  if (!bulkLines.value.length) {
    bulkErrors.value = { items: t('Enter a quantity for at least one product.') }
    return
  }
  bulkErrors.value = {}
  savingBulk.value = true
  router.post(
    route('stock.bulk-restock', { branch: branchParam.value }),
    {
      supplier: bulkSupplier.value || null,
      items: bulkLines.value.map((r) => ({
        id: r.id,
        quantity: Number(r.add),
        cost_price: r.new_cost === '' ? null : Number(r.new_cost),
      })),
    },
    {
      preserveState: true,
      only: ['products', 'categories', 'units', 'filters'],
      onSuccess: () => { showBulk.value = false; savingBulk.value = false },
      onError: (e) => { savingBulk.value = false; bulkErrors.value = e },
    }
  )
}

/* ---- Categories & units (owner-managed) ---- */
const showManage = ref(false)
const drafts = ref({ category: '', unit: '' })
const editTerm = ref(null) // { id, type, name }

const openManage = () => {
  editTerm.value = null
  drafts.value = { category: '', unit: '' }
  showManage.value = true
}

const addTerm = (type) => {
  const name = (drafts.value[type] || '').trim()
  if (!name) return
  router.post(route('stock-options.store'), { type, name }, {
    preserveState: true,
    preserveScroll: true,
    only: ['categories', 'units'],
    onSuccess: () => (drafts.value[type] = ''),
  })
}

const saveTerm = () => {
  const name = (editTerm.value?.name || '').trim()
  if (!name) return
  router.put(route('stock-options.update', editTerm.value.id), { name }, {
    preserveState: true,
    preserveScroll: true,
    // A rename rewrites every product that used the old spelling.
    only: ['categories', 'units', 'products'],
    onSuccess: () => (editTerm.value = null),
  })
}

/* ---- Confirmation popups ---- */
const pending = ref(null)

const runPending = () => {
  pending.value?.run?.()
  pending.value = null
}

const askDeleteProduct = (p) =>
  (pending.value = {
    title: t('Delete product?'),
    message: t('{name} and its stock history entry will be removed. This cannot be undone.', { name: p.name }),
    confirmLabel: t('Delete'),
    run: () => router.delete(route('products.destroy', p.id), { only: ['products', 'categories', 'units'] }),
  })

const askDeleteTerm = (term) =>
  (pending.value = {
    title: term.type === 'category' ? t('Remove category?') : t('Remove unit?'),
    message: t('{name} will no longer be offered when adding products.', { name: term.name }),
    confirmLabel: t('Remove'),
    run: () =>
      router.delete(route('stock-options.destroy', term.id), {
        preserveState: true,
        preserveScroll: true,
        only: ['categories', 'units'],
      }),
  })

const margin = (p) => Number(p.selling_price) - Number(p.cost_price)
const badge = (p) => (p.status === 'out' ? 'text-red-600 bg-red-100' : p.status === 'low' ? 'text-orange-600 bg-orange-100' : 'text-emerald-600 bg-emerald-100')

/* ?restock=1 deep link: open the restock flow on the first product. */
onMounted(() => {
  const q = new URLSearchParams(window.location.search)
  if (q.has('restock') && restockFirst.value) openRestock(restockFirst.value)
})
</script>

<template>
  <Head :title="t('Stock')" />
  <AppLayout>
    <Toaster />
    <div class="md:max-w-3xl mx-auto">
      <header class="mb-4 flex items-center justify-between gap-2">
        <h1 class="text-xl font-bold text-forest-dark">{{ t('Stock') }}</h1>
        <div class="flex items-center gap-2">
          <button
            class="grid h-10 w-10 place-items-center rounded-xl border border-warm bg-white text-forest-dark transition-colors duration-150 hover:bg-cream active:scale-95"
            :aria-label="t('Bulk restock')"
            :title="t('Bulk restock')"
            @click="openBulk"
          >
            <PackagePlus class="h-4 w-4" />
          </button>
          <button
            class="grid h-10 w-10 place-items-center rounded-xl border border-warm bg-white text-forest-dark transition-colors duration-150 hover:bg-cream active:scale-95"
            :aria-label="t('Categories & units')"
            :title="t('Categories & units')"
            @click="openManage"
          >
            <SlidersHorizontal class="h-4 w-4" />
          </button>
          <button class="flex h-10 items-center gap-1 rounded-xl bg-forest px-4 text-sm font-semibold text-white active:scale-[0.98]" @click="openProductForm()">
            <Plus class="h-4 w-4" /> {{ t('Product') }}
          </button>
        </div>
      </header>

      <div class="mb-3 flex gap-2">
        <div class="relative flex-1">
          <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-stone-400" />
          <input class="input pl-9" :placeholder="t('Search products…')" v-model="search" @input="onSearch" />
        </div>
        <select class="input !h-11 w-[10rem] shrink-0 py-0 text-base" v-model="category" @change="reload()">
          <option value="all">{{ t('All categories') }}</option>
          <option v-for="c in props.categories" :key="c.id" :value="c.name">{{ c.name }}</option>
        </select>
      </div>

      <div class="no-scrollbar mb-3 flex gap-2 overflow-x-auto">
        <button v-for="c in statusChips" :key="c.key" class="chip" :class="status === c.key ? 'chip-active' : 'chip-idle'" @click="(status = c.key, reload())">
          {{ c.label }}
        </button>
      </div>

      <div v-if="props.products?.length" class="space-y-3">
        <article v-for="p in props.products" :key="p.id" class="rounded-2xl border border-warm bg-white p-4 shadow-card">
          <div class="flex gap-3">
            <img v-if="p.photo_url" :src="p.photo_url" :alt="p.name" class="h-14 w-14 shrink-0 rounded-xl border border-warm object-cover" />
            <span v-else class="grid h-14 w-14 shrink-0 place-items-center rounded-xl bg-forest/10 text-lg font-extrabold text-forest">{{ p.name.slice(0, 1) }}</span>
            <div class="min-w-0 flex-1">
              <div class="flex items-center gap-2">
                <h2 class="min-w-0 flex-1 truncate font-bold text-forest-dark">{{ p.name }}</h2>
                <span class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide" :class="badge(p)">
                  {{ p.status === 'out' ? t('Out of stock') : p.status === 'low' ? t('Low') : t('Okay') }}
                </span>
              </div>
              <p class="text-[11px] text-forest-muted">
                {{ p.category }} · {{ p.quantity }} {{ p.unit }} · {{ t('margin') }} {{ peso(margin(p)) }}
                <template v-if="p.branch_name"> · {{ p.branch_name }}</template>
              </p>
              <p class="text-[11px] text-forest-muted">{{ t('Cost') }} {{ peso(p.cost_price) }} · {{ t('Sell') }} {{ peso(p.selling_price) }}</p>
              <p v-if="p.expiration_date" class="text-[11px] text-stone-500">{{ t('Expires {date}', { date: p.expiration_date }) }}</p>
              <p v-if="p.is_dead_stock" class="text-[11px] font-semibold text-orange-600">{{ t('⚠️ No sales in 30 days — dead stock') }}</p>
            </div>
          </div>
          <div class="mt-3 flex gap-2">
            <button class="h-9 flex-1 rounded-xl bg-forest/10 text-xs font-bold text-forest hover:bg-forest/15 active:scale-[0.98]" @click="openRestock(p)">{{ t('Restock') }}</button>
            <button class="h-9 flex-1 rounded-xl bg-cream text-xs font-bold text-forest-dark hover:bg-warm active:scale-[0.98]" @click="openProductForm(p)">{{ t('Edit') }}</button>
            <button class="h-9 flex-1 rounded-xl bg-red-50 text-xs font-bold text-red-600 hover:bg-red-100 active:scale-[0.98]" @click="askDeleteProduct(p)">{{ t('Delete') }}</button>
          </div>
        </article>
      </div>
      <EmptyState v-else :icon="Boxes" :title="t('No products found')" :subtitle="t('Add a product to start tracking stock.')" class="mt-6">
        <template #cta>
          <button class="rounded-xl bg-forest px-4 py-2 text-sm font-semibold text-white" @click="openProductForm()">{{ t('Add Product') }}</button>
        </template>
      </EmptyState>
    </div>

    <!-- Product form (full-screen sheet) -->
    <Teleport to="body">
      <div v-if="showProductForm" class="fixed inset-0 z-50 flex flex-col bg-surface print-hide">
        <header class="flex items-center justify-between border-b border-warm bg-white px-4 py-3">
          <h2 class="font-bold text-forest-dark">{{ editing ? t('Edit Product') : t('New Product') }}</h2>
          <button class="tap-target grid place-items-center" @click="showProductForm = false" :aria-label="t('Close')"><XMark class="h-5 w-5" /></button>
        </header>
        <div class="flex-1 overflow-y-auto p-4 space-y-3">
          <FormErrors :errors="productErrors" />
          <div class="rounded-2xl border border-warm bg-white p-4">
            <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Photo (private, signed URL only)') }}</label>
            <div v-if="form.photoPreview" class="flex items-center gap-3">
              <img :src="form.photoPreview" class="h-20 w-20 rounded-xl object-cover border border-warm" />
              <button class="text-xs font-semibold text-red-600" @click="(removePhoto(), (form.photoPreview = null))">{{ t('Remove') }}</button>
            </div>
            <label v-else class="flex h-24 cursor-pointer flex-col items-center justify-center gap-1 rounded-xl border border-dashed border-warm text-xs font-semibold text-forest-muted hover:border-forest/50">
              <Camera class="h-5 w-5" /> {{ t('Upload photo') }}
              <input type="file" accept="image/*" class="hidden" @change="uploadPhoto" />
            </label>
          </div>

          <div>
            <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Product name') }}</label>
            <input class="input" v-model="form.name" :placeholder="t('e.g. Lucky Me Pancit Canton')" />
          </div>

          <div class="grid grid-cols-2 gap-3">
            <div>
              <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Category') }}</label>
              <select class="input" v-model="form.category">
                <option v-for="c in categoryOptions" :key="c" :value="c">{{ c }}</option>
                <option :value="NEW">{{ t('+ New category') }}</option>
              </select>
              <input v-if="form.category === NEW" class="input mt-2" v-model="form.customCategory" :placeholder="t('Category name')" />
            </div>
            <div>
              <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Unit') }}</label>
              <select class="input" v-model="form.unit">
                <option v-for="u in unitOptions" :key="u" :value="u">{{ u }}</option>
                <option :value="NEW">{{ t('+ New unit') }}</option>
              </select>
              <input v-if="form.unit === NEW" class="input mt-2" v-model="form.customUnit" :placeholder="t('e.g. tubo, tray')" />
            </div>
          </div>

          <div class="grid grid-cols-2 gap-3">
            <div>
              <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Cost price') }}</label>
              <input class="input" inputmode="decimal" v-model="form.cost_price" placeholder="₱0.00" />
            </div>
            <div>
              <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Selling price') }}</label>
              <input class="input" inputmode="decimal" v-model="form.selling_price" placeholder="₱0.00" />
            </div>
          </div>

          <BranchSelect v-model="form.branch_id" />

          <div class="grid grid-cols-2 gap-3">
            <div v-if="!editing">
              <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Quantity') }}</label>
              <input class="input" inputmode="numeric" v-model="form.quantity" placeholder="0" />
            </div>
            <div>
              <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Low stock threshold') }}</label>
              <input class="input" inputmode="numeric" v-model="form.low_stock_threshold" />
            </div>
          </div>

          <div>
            <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Expiration date (optional)') }}</label>
            <input class="input" type="date" v-model="form.expiration_date" />
          </div>

          <button class="h-12 w-full rounded-xl bg-forest font-semibold text-white active:scale-[0.98] disabled:opacity-40" :disabled="savingProduct" @click="saveProduct">
            {{ editing ? t('Save changes') : t('Add product') }}
          </button>
        </div>
      </div>
    </Teleport>

    <!-- Restock bottom sheet -->
    <Sheet :open="showRestock" :title="t('Restock: {name}', { name: restockTarget?.name || '' })" :action-label="savingRestock ? t('Saving…') : t('Save restock')" :action-disabled="savingRestock" @close="showRestock = false" @submit="saveRestock">
      <FormErrors :errors="restockErrors" />
      <p class="mb-3 text-sm font-semibold text-forest-dark">{{ restockTarget?.name }}</p>
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Quantity added') }}</label>
          <input class="input" inputmode="numeric" v-model="restockForm.quantity" placeholder="0" />
        </div>
        <div>
          <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('New cost price') }}</label>
          <input class="input" inputmode="decimal" v-model="restockForm.cost_price" placeholder="₱0.00" />
        </div>
      </div>
      <div class="mt-3">
        <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Supplier (optional)') }}</label>
        <input class="input" v-model="restockForm.supplier" :placeholder="t('e.g. Divisoria supplier')" />
      </div>
      <div class="mt-3 rounded-xl bg-forest/5 p-3 text-xs font-medium text-forest-muted">
        {{ t('New stock level:') }} <b class="text-forest-dark">{{ newStock }} {{ restockTarget?.unit }}</b>
        · {{ t('Cost in P&L:') }} <b class="text-forest-dark">{{ peso(Number(restockForm.quantity || 0) * Number(restockForm.cost_price || 0)) }}</b>
      </div>
    </Sheet>

    <!-- Bulk restock: many products, one supplier, one expense line each -->
    <Sheet :open="showBulk" :title="t('Bulk restock')" :action-label="savingBulk ? t('Saving…') : t('Save restock')" :action-disabled="savingBulk" @close="showBulk = false" @submit="saveBulk">
      <FormErrors :errors="bulkErrors" />
      <p class="mb-3 text-[11px] leading-snug text-forest-muted">
        {{ t('Type how many you received. Products left at 0 are skipped.') }}
      </p>
      <div class="mb-3">
        <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Supplier (optional)') }}</label>
        <input class="input" v-model="bulkSupplier" :placeholder="t('e.g. Divisoria supplier')" />
      </div>

      <div v-if="bulkRows.length" class="-mx-1 max-h-[46vh] space-y-2 overflow-y-auto px-1">
        <div v-for="r in bulkRows" :key="r.id" class="rounded-xl border border-warm bg-cream/40 p-2.5" :class="Number(r.add) > 0 ? 'border-forest/40 bg-forest/5' : ''">
          <div class="mb-2 flex items-baseline justify-between gap-2">
            <span class="min-w-0 truncate text-sm font-semibold text-forest-dark">{{ r.name }}</span>
            <span class="shrink-0 text-[11px] text-forest-muted">{{ r.quantity }} {{ r.unit }}</span>
          </div>
          <div class="grid grid-cols-2 gap-2">
            <div>
              <label class="mb-1 block text-[10px] font-semibold uppercase tracking-wide text-forest-muted">{{ t('Add qty') }}</label>
              <input class="input !h-10 !py-0 text-center font-bold" inputmode="numeric" v-model="r.add" placeholder="0" />
            </div>
            <div>
              <label class="mb-1 block text-[10px] font-semibold uppercase tracking-wide text-forest-muted">{{ t('Cost each') }}</label>
              <input class="input !h-10 !py-0 text-center" inputmode="decimal" v-model="r.new_cost" placeholder="₱0.00" />
            </div>
          </div>
        </div>
      </div>
      <EmptyState v-else :icon="Boxes" :title="t('No products to restock')" :subtitle="t('Add a product first.')" class="mt-2" />

      <div class="mt-3 rounded-xl bg-forest/5 p-3 text-xs font-medium text-forest-muted">
        {{ t('Products in this restock:') }} <b class="text-forest-dark">{{ bulkLines.length }}</b>
        · {{ t('Cost in P&L:') }} <b class="text-forest-dark">{{ peso(bulkTotal) }}</b>
      </div>
    </Sheet>

    <!-- Categories & units -->
    <Sheet :open="showManage" :title="t('Categories & units')" @close="showManage = false">
      <p class="mb-4 text-[11px] leading-snug text-forest-muted">
        {{ t('These are the choices offered when adding a product. Renaming updates every product that uses the old name.') }}
      </p>

      <section v-for="group in [
        { type: 'category', title: t('Categories'), rows: props.categories, placeholder: t('e.g. Frozen') },
        { type: 'unit', title: t('Units'), rows: props.units, placeholder: t('e.g. tubo, tray') },
      ]" :key="group.type" class="mb-5">
        <h3 class="mb-2 text-xs font-bold uppercase tracking-wider text-forest-muted">{{ group.title }}</h3>

        <div class="flex gap-2">
          <input
            class="input flex-1"
            v-model="drafts[group.type]"
            :placeholder="group.placeholder"
            @keyup.enter="addTerm(group.type)"
          />
          <button
            class="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-forest text-white transition active:scale-95 disabled:opacity-40"
            :disabled="!drafts[group.type].trim()"
            :aria-label="t('Add')"
            @click="addTerm(group.type)"
          >
            <Plus class="h-5 w-5" />
          </button>
        </div>

        <ul class="mt-2 overflow-hidden rounded-xl border border-warm bg-white">
          <li v-for="row in group.rows" :key="row.id" class="flex items-center gap-2 border-b border-warm/70 px-3 py-2 last:border-0">
            <template v-if="editTerm?.id === row.id">
              <input class="input !h-9 flex-1 !py-0" v-model="editTerm.name" @keyup.enter="saveTerm" />
              <button class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-forest text-white active:scale-95" :aria-label="t('Save')" @click="saveTerm">
                <Check class="h-4 w-4" />
              </button>
              <button class="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-cream text-forest-dark active:scale-95" :aria-label="t('Cancel')" @click="editTerm = null">
                <XMark class="h-4 w-4" />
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
                @click="editTerm = { id: row.id, type: row.type, name: row.name }"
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
          <li v-if="!group.rows.length" class="px-3 py-3 text-xs text-forest-muted">{{ t('Nothing here yet.') }}</li>
        </ul>
      </section>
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
