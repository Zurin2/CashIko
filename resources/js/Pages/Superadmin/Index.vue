<script setup>
/**
 * Superadmin (§8.16): standalone developer panel, outside AppLayout.
 * Reached only by a superadmin account; the server middleware is the gate.
 */
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import {
  BadgePercent, Crown, HandCoins, LogOut, Pencil, Plus, ShieldCheck,
  ShoppingBag, Store, Trash2, Users as UsersIcon,
} from 'lucide-vue-next'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import Toaster from '@/Components/Toaster.vue'
import { peso, friendlyDate } from '@/lib/format'
import { t } from '@/lib/i18n'

const props = defineProps({
  users: { type: Array, default: () => [] },
  businesses: { type: Array, default: () => [] },
  promos: { type: Array, default: () => [] },
  totals: { type: Object, default: () => ({}) },
})

const tab = ref('users')
const logout = () => router.post(route('logout'))

/* ---------------- promo codes ---------------- */

const blankPromo = () => ({
  code: '',
  description: '',
  discount_type: 'percent',
  discount_value: 10,
  trial_days: 0,
  max_redemptions: null,
  ends_at: '',
  is_active: true,
})

const showForm = ref(false)
const editing = ref(null)
const form = ref(blankPromo())
const errors = ref({})
const busy = ref(false)
const pendingDelete = ref(null)

const openCreate = () => {
  editing.value = null
  form.value = blankPromo()
  errors.value = {}
  showForm.value = true
}

const openEdit = (promo) => {
  editing.value = promo
  form.value = {
    code: promo.code,
    description: promo.description || '',
    discount_type: promo.discount_type,
    discount_value: promo.discount_value,
    trial_days: promo.trial_days,
    max_redemptions: promo.max_redemptions,
    ends_at: promo.ends_at || '',
    is_active: promo.is_active,
  }
  errors.value = {}
  showForm.value = true
}

const closeForm = () => {
  if (!busy.value) showForm.value = false
}

const save = () => {
  if (busy.value) return
  busy.value = true
  errors.value = {}
  const options = {
    preserveScroll: true,
    onError: (e) => { errors.value = e },
    onSuccess: () => { showForm.value = false },
    onFinish: () => { busy.value = false },
  }

  if (editing.value) {
    router.put(route('superadmin.promos.update', editing.value.id), form.value, options)
  } else {
    router.post(route('superadmin.promos.store'), form.value, options)
  }
}

const toggle = (promo) => {
  router.post(route('superadmin.promos.toggle', promo.id), {}, { preserveScroll: true })
}

const confirmDelete = () => {
  if (!pendingDelete.value) return
  router.delete(route('superadmin.promos.destroy', pendingDelete.value.id), {
    preserveScroll: true,
    onFinish: () => { pendingDelete.value = null },
  })
}

const discountLabel = (promo) =>
  promo.discount_type === 'percent'
    ? `${promo.discount_value}%`
    : peso(promo.discount_value)

const usageLabel = (promo) =>
  promo.max_redemptions === null
    ? t('{count} used · unlimited', { count: promo.redemptions_count })
    : t('{count} / {max} used', { count: promo.redemptions_count, max: promo.max_redemptions })
</script>

<template>
  <Head :title="t('Superadmin')" />
  <div class="min-h-dvh bg-surface">
    <Toaster />
    <header class="border-b border-warm bg-white">
      <div class="mx-auto flex max-w-4xl items-center gap-3 px-4 py-3">
        <span class="grid h-9 w-9 place-items-center rounded-xl bg-forest text-white">
          <ShieldCheck class="h-5 w-5" />
        </span>
        <h1 class="flex-1 text-xl font-bold text-forest-dark">{{ t('Superadmin') }}</h1>
        <button
          type="button"
          class="flex h-9 items-center gap-1.5 rounded-xl border border-warm px-3 text-xs font-bold text-forest-muted transition-colors duration-150 hover:bg-cream hover:text-forest focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-forest/40"
          @click="logout"
        >
          <LogOut class="h-3.5 w-3.5" /> {{ t('Log out') }}
        </button>
      </div>
    </header>

    <main class="mx-auto max-w-4xl px-4 py-5">
      <section class="grid grid-cols-2 gap-3 md:grid-cols-4">
        <div class="rounded-2xl border border-warm bg-white p-4 shadow-card">
          <div class="text-[10px] font-bold uppercase text-stone-500">{{ t('Total users') }}</div>
          <div class="text-peso text-2xl text-forest-dark">{{ totals.users }}</div>
        </div>
        <div class="rounded-2xl border border-warm bg-white p-4 shadow-card">
          <div class="text-[10px] font-bold uppercase text-stone-500">{{ t('Businesses') }}</div>
          <div class="text-peso text-2xl text-forest-dark">{{ totals.businesses }}</div>
        </div>
        <div class="rounded-2xl border border-warm bg-white p-4 shadow-card">
          <div class="text-[10px] font-bold uppercase text-stone-500">{{ t('Total sales') }}</div>
          <div class="text-peso text-2xl text-forest-dark">{{ peso(totals.sales_total) }}</div>
        </div>
        <div class="rounded-2xl border border-warm bg-white p-4 shadow-card">
          <div class="text-[10px] font-bold uppercase text-stone-500">{{ t('Utang (all)') }}</div>
          <div class="text-peso text-2xl text-orange-600">{{ peso(totals.utang_outstanding) }}</div>
        </div>
      </section>

      <div class="my-4 flex gap-2 rounded-2xl border border-warm bg-white p-1.5 shadow-card">
        <button
          class="tap-target flex flex-1 items-center justify-center gap-1.5 rounded-xl text-sm font-bold"
          :class="tab === 'users' ? 'bg-forest text-white' : 'text-forest-muted'"
          @click="tab = 'users'"
        >
          <UsersIcon class="h-4 w-4" /> {{ t('Users') }} ({{ users.length }})
        </button>
        <button
          class="tap-target flex flex-1 items-center justify-center gap-1.5 rounded-xl text-sm font-bold"
          :class="tab === 'businesses' ? 'bg-forest text-white' : 'text-forest-muted'"
          @click="tab = 'businesses'"
        >
          <Store class="h-4 w-4" /> {{ t('Businesses') }} ({{ businesses.length }})
        </button>
        <button
          class="tap-target flex flex-1 items-center justify-center gap-1.5 rounded-xl text-sm font-bold"
          :class="tab === 'promos' ? 'bg-forest text-white' : 'text-forest-muted'"
          @click="tab = 'promos'"
        >
          <BadgePercent class="h-4 w-4" /> {{ t('Promos') }} ({{ promos.length }})
        </button>
      </div>

      <div v-if="tab === 'users'" class="divide-y divide-warm overflow-hidden rounded-2xl border border-warm bg-white shadow-card">
        <div v-for="u in users" :key="u.id" class="flex items-center gap-3 px-4 py-3">
          <span class="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-forest/10 font-bold text-forest">{{ (u.full_name || u.email).slice(0, 1).toUpperCase() }}</span>
          <div class="min-w-0 flex-1">
            <div class="flex items-center gap-1.5">
              <span class="truncate text-sm font-bold text-forest-dark">{{ u.full_name }}</span>
              <ShieldCheck v-if="u.is_superadmin" class="h-3.5 w-3.5 text-mango" />
            </div>
            <div class="truncate text-[11px] text-forest-muted">{{ u.email }}</div>
            <div class="text-[11px] text-stone-500">{{ u.business_name || t('No business yet') }}</div>
          </div>
          <span class="rounded-full bg-stone-100 px-2 py-0.5 text-[9px] font-bold uppercase text-stone-500">{{ t('user') }}</span>
        </div>
      </div>

      <div v-else-if="tab === 'businesses'" class="space-y-3">
        <article v-for="b in businesses" :key="b.id" class="rounded-2xl border border-warm bg-white p-4 shadow-card">
          <div class="flex items-center justify-between gap-2">
            <div class="min-w-0">
              <div class="flex items-center gap-1.5">
                <h2 class="truncate font-bold text-forest-dark">{{ b.name }}</h2>
                <Crown v-if="b.plan === 'premium'" class="h-3.5 w-3.5 shrink-0 text-mango" />
              </div>
              <div class="text-[11px] text-forest-muted">{{ b.type }} · {{ b.location }} · {{ b.owner_email }}</div>
            </div>
            <span class="rounded-full px-2.5 py-1 text-[9px] font-extrabold uppercase" :class="b.plan === 'premium' ? 'bg-mango text-white' : 'bg-stone-200 text-stone-500'">{{ b.plan }}</span>
          </div>
          <div class="mt-3 grid grid-cols-4 gap-2 text-center text-xs">
            <div class="rounded-xl bg-cream py-2"><div class="font-bold text-forest-dark">{{ peso(b.sales_total) }}</div><div class="text-stone-500">{{ t('Sales') }}</div></div>
            <div class="rounded-xl bg-cream py-2"><div class="font-bold" :class="b.profit >= 0 ? 'text-emerald-600' : 'text-red-600'">{{ peso(b.profit) }}</div><div class="text-stone-500">{{ t('Profit') }}</div></div>
            <div class="rounded-xl bg-cream py-2"><div class="font-bold text-orange-600">{{ peso(b.utang_outstanding) }}</div><div class="text-stone-500">{{ t('Utang') }}</div></div>
            <div class="rounded-xl bg-cream py-2"><div class="font-bold text-forest-dark">{{ b.products_count }}</div><div class="text-stone-500">{{ t('Products') }}</div></div>
          </div>
          <p class="mt-2 text-[10px] text-stone-500">{{ t('Last sale {last} · joined {joined}', { last: b.last_sale ? friendlyDate(b.last_sale) : '—', joined: friendlyDate(b.created_date) }) }}</p>
        </article>
      </div>

      <div v-else class="space-y-3">
        <div class="flex items-center justify-between gap-3">
          <div>
            <h2 class="text-sm font-bold text-forest-dark">{{ t('Promo codes') }}</h2>
            <p class="text-[11px] text-forest-muted">{{ t('Discounts and extra free days applied at checkout.') }}</p>
          </div>
          <button
            type="button"
            class="flex h-9 items-center gap-1.5 rounded-xl bg-forest px-3 text-xs font-bold text-white transition-colors duration-150 hover:bg-forest-dark focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-forest/40 focus-visible:ring-offset-2"
            @click="openCreate"
          >
            <Plus class="h-4 w-4" /> {{ t('New promo') }}
          </button>
        </div>

        <section v-if="showForm" class="rounded-2xl border border-forest/30 bg-white p-4 shadow-card">
          <h3 class="text-sm font-bold text-forest-dark">{{ editing ? t('Edit promo') : t('New promo') }}</h3>

          <div class="mt-3 grid gap-3 sm:grid-cols-2">
            <label class="block">
              <span class="text-[10px] font-bold uppercase tracking-wide text-stone-500">{{ t('Code') }}</span>
              <input v-model="form.code" type="text" maxlength="40" placeholder="WELCOME10" class="mt-1 h-10 w-full rounded-xl border border-warm bg-white px-3 text-sm font-semibold uppercase tracking-wide text-forest-dark focus:border-forest focus:outline-none focus:ring-1 focus:ring-forest/30" />
              <span v-if="errors.code" class="mt-1 block text-[11px] font-semibold text-red-600">{{ errors.code }}</span>
            </label>

            <label class="block">
              <span class="text-[10px] font-bold uppercase tracking-wide text-stone-500">{{ t('Description') }}</span>
              <input v-model="form.description" type="text" maxlength="160" placeholder="Launch offer" class="mt-1 h-10 w-full rounded-xl border border-warm bg-white px-3 text-sm text-forest-dark focus:border-forest focus:outline-none focus:ring-1 focus:ring-forest/30" />
              <span v-if="errors.description" class="mt-1 block text-[11px] font-semibold text-red-600">{{ errors.description }}</span>
            </label>

            <label class="block">
              <span class="text-[10px] font-bold uppercase tracking-wide text-stone-500">{{ t('Discount type') }}</span>
              <select v-model="form.discount_type" class="mt-1 h-10 w-full rounded-xl border border-warm bg-white px-3 text-sm text-forest-dark focus:border-forest focus:outline-none focus:ring-1 focus:ring-forest/30">
                <option value="percent">{{ t('Percent off') }}</option>
                <option value="fixed">{{ t('Peso amount off') }}</option>
              </select>
            </label>

            <label class="block">
              <span class="text-[10px] font-bold uppercase tracking-wide text-stone-500">{{ form.discount_type === 'percent' ? t('Percent off') : t('Amount off (₱)') }}</span>
              <input v-model.number="form.discount_value" type="number" min="0" :max="form.discount_type === 'percent' ? 100 : undefined" step="0.01" class="mt-1 h-10 w-full rounded-xl border border-warm bg-white px-3 text-sm text-forest-dark focus:border-forest focus:outline-none focus:ring-1 focus:ring-forest/30" />
              <span v-if="errors.discount_value" class="mt-1 block text-[11px] font-semibold text-red-600">{{ errors.discount_value }}</span>
            </label>

            <label class="block">
              <span class="text-[10px] font-bold uppercase tracking-wide text-stone-500">{{ t('Extra free days') }}</span>
              <input v-model.number="form.trial_days" type="number" min="0" max="365" class="mt-1 h-10 w-full rounded-xl border border-warm bg-white px-3 text-sm text-forest-dark focus:border-forest focus:outline-none focus:ring-1 focus:ring-forest/30" />
              <span class="mt-1 block text-[10px] text-stone-500">{{ t('Added to the paid period as a free trial extension.') }}</span>
              <span v-if="errors.trial_days" class="mt-1 block text-[11px] font-semibold text-red-600">{{ errors.trial_days }}</span>
            </label>

            <label class="block">
              <span class="text-[10px] font-bold uppercase tracking-wide text-stone-500">{{ t('Max redemptions') }}</span>
              <input v-model.number="form.max_redemptions" type="number" min="1" placeholder="Unlimited" class="mt-1 h-10 w-full rounded-xl border border-warm bg-white px-3 text-sm text-forest-dark placeholder:text-stone-400 focus:border-forest focus:outline-none focus:ring-1 focus:ring-forest/30" />
              <span v-if="errors.max_redemptions" class="mt-1 block text-[11px] font-semibold text-red-600">{{ errors.max_redemptions }}</span>
            </label>

            <label class="block">
              <span class="text-[10px] font-bold uppercase tracking-wide text-stone-500">{{ t('Expires on') }}</span>
              <input v-model="form.ends_at" type="date" class="mt-1 h-10 w-full rounded-xl border border-warm bg-white px-3 text-sm text-forest-dark focus:border-forest focus:outline-none focus:ring-1 focus:ring-forest/30" />
              <span v-if="errors.ends_at" class="mt-1 block text-[11px] font-semibold text-red-600">{{ errors.ends_at }}</span>
            </label>

            <label class="flex items-center gap-2 self-end pb-2">
              <input v-model="form.is_active" type="checkbox" class="h-4 w-4 rounded border-warm text-forest focus:ring-forest/40" />
              <span class="text-sm font-semibold text-forest-dark">{{ t('Active') }}</span>
            </label>
          </div>

          <div class="mt-4 flex gap-2">
            <button type="button" class="h-10 flex-1 rounded-xl bg-forest text-sm font-bold text-white transition-colors duration-150 hover:bg-forest-dark" :disabled="busy" @click="save">
              {{ busy ? t('Saving…') : t('Save promo') }}
            </button>
            <button type="button" class="h-10 flex-1 rounded-xl border border-warm text-sm font-semibold text-forest-muted transition-colors duration-150 hover:bg-cream" :disabled="busy" @click="closeForm">
              {{ t('Cancel') }}
            </button>
          </div>
        </section>

        <article v-for="p in promos" :key="p.id" class="rounded-2xl border border-warm bg-white p-4 shadow-card">
          <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
              <div class="flex items-center gap-2">
                <code class="text-base font-extrabold tracking-wide text-forest-dark">{{ p.code }}</code>
                <span
                  class="rounded-full px-2 py-0.5 text-[9px] font-extrabold uppercase"
                  :class="p.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-stone-100 text-stone-500'"
                >{{ p.is_active ? t('Active') : t('Off') }}</span>
              </div>
              <p v-if="p.description" class="mt-0.5 text-[12px] text-forest-muted">{{ p.description }}</p>
            </div>
            <div class="flex items-center gap-1">
              <button type="button" class="grid h-8 w-8 place-items-center rounded-lg text-forest-muted transition-colors hover:bg-cream hover:text-forest" :aria-label="t('Edit')" @click="openEdit(p)">
                <Pencil class="h-4 w-4" />
              </button>
              <button type="button" class="grid h-8 w-8 place-items-center rounded-lg text-forest-muted transition-colors hover:bg-cream hover:text-forest" :aria-label="t('Toggle')" @click="toggle(p)">
                <BadgePercent class="h-4 w-4" />
              </button>
              <button type="button" class="grid h-8 w-8 place-items-center rounded-lg text-red-500 transition-colors hover:bg-red-50" :aria-label="t('Delete')" @click="pendingDelete = p">
                <Trash2 class="h-4 w-4" />
              </button>
            </div>
          </div>

          <div class="mt-3 grid grid-cols-3 gap-2 text-center text-xs">
            <div class="rounded-xl bg-cream py-2">
              <div class="font-bold text-forest-dark">{{ discountLabel(p) }}</div>
              <div class="text-stone-500">{{ t('Discount') }}</div>
            </div>
            <div class="rounded-xl bg-cream py-2">
              <div class="font-bold text-forest-dark">+{{ p.trial_days }} {{ t('days') }}</div>
              <div class="text-stone-500">{{ t('Free trial') }}</div>
            </div>
            <div class="rounded-xl bg-cream py-2">
              <div class="font-bold text-forest-dark">{{ p.redemptions_count }}</div>
              <div class="text-stone-500">{{ p.max_redemptions === null ? t('Unlimited') : t('of {max}', { max: p.max_redemptions }) }}</div>
            </div>
          </div>

          <p class="mt-2 text-[10px] text-stone-500">
            {{ usageLabel(p) }}<template v-if="p.ends_at"> · {{ t('ends {date}', { date: friendlyDate(p.ends_at) }) }}</template>
          </p>
        </article>

        <p v-if="!promos.length && !showForm" class="rounded-2xl border border-dashed border-warm bg-white px-4 py-8 text-center text-sm text-forest-muted">
          {{ t('No promo codes yet. Create one to offer a discount or extra trial days.') }}
        </p>
      </div>
    </main>

    <ConfirmDialog
      :open="!!pendingDelete"
      :title="t('Delete promo code')"
      :message="pendingDelete ? t('Delete {code}? This cannot be undone.', { code: pendingDelete.code }) : ''"
      :confirm-label="t('Delete')"
      @cancel="pendingDelete = null"
      @confirm="confirmDelete"
    />
  </div>
</template>
