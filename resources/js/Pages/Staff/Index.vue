<script setup>
/**
 * Staff accounts (owner only). One login per branch in the demo, N allowed in
 * the model. Email and password are shown per branch so the owner can hand the
 * login to the cashier; the password is stored encrypted at rest.
 */
import { computed, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { Plus, Pencil, Trash2, Eye, EyeOff, UserRound, ShieldCheck } from 'lucide-vue-next'
import AppLayout from '@/Layouts/AppLayout.vue'
import Sheet from '@/Components/Sheet.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import FormErrors from '@/Components/FormErrors.vue'
import Toaster from '@/Components/Toaster.vue'
import { t } from '@/lib/i18n'

const props = defineProps({ branches: Array, staff: Array })

/* Branch order stays the business order; staff fall in under their branch. */
const grouped = computed(() =>
  props.branches.map((b) => ({ ...b, staff: props.staff.filter((s) => s.branch_id === b.id) }))
)
const total = computed(() => props.staff.length)

const revealed = ref({})
const toggle = (id) => { revealed.value[id] = !revealed.value[id] }

const showForm = ref(false)
const editing = ref(null)
const saving = ref(false)
const errors = ref({})
const form = ref({ name: '', email: '', password: '', branch_id: '' })

const openForm = (person = null) => {
  editing.value = person
  form.value = person
    ? { name: person.name, email: person.email, password: '', branch_id: person.branch_id }
    : { name: '', email: '', password: '', branch_id: props.branches[0]?.id ?? '' }
  errors.value = {}
  showForm.value = true
}

const save = () => {
  saving.value = true
  const payload = { ...form.value }
  if (editing.value) {
    router.post(route('staff.update', editing.value.id), payload, {
      onSuccess: () => { showForm.value = false; saving.value = false },
      onError: (e) => { saving.value = false; errors.value = e },
    })
  } else {
    router.post(route('staff.store'), payload, {
      onSuccess: () => { showForm.value = false; saving.value = false },
      onError: (e) => { saving.value = false; errors.value = e },
    })
  }
}

const pending = ref(null)
const remove = (person) => {
  pending.value = {
    title: t('Remove staff?'),
    message: t('Delete {name}? They will no longer be able to sign in.', { name: person.name }),
    confirmLabel: t('Remove'),
    danger: true,
    run: () => router.delete(route('staff.destroy', person.id)),
  }
}
const runPending = () => { pending.value?.run?.(); pending.value = null }
</script>

<template>
  <Head :title="t('Staff accounts')" />
  <AppLayout>
    <Toaster />
    <div class="mx-auto md:max-w-3xl">
      <header class="mb-4 flex items-start justify-between gap-3">
        <div>
          <h1 class="text-xl font-bold text-forest-dark">{{ t('Staff accounts') }}</h1>
          <p class="mt-0.5 flex items-center gap-1 text-[11px] text-forest-muted">
            <ShieldCheck class="h-3.5 w-3.5" />
            {{ t('Only you see this page. Staff can use POS, stock, utang and expenses for their own branch.') }}
          </p>
        </div>
        <button class="flex h-10 shrink-0 items-center gap-1 rounded-xl bg-forest px-4 text-sm font-semibold text-white active:scale-[0.98]" @click="openForm()">
          <Plus class="h-4 w-4" /> {{ t('Add staff') }}
        </button>
      </header>

      <p v-if="!total" class="mb-3 text-sm text-forest-muted">
        {{ t('No staff accounts yet. Add one for each branch so the cashier has their own login.') }}
      </p>

      <div class="space-y-3">
        <section v-for="b in grouped" :key="b.id" class="overflow-hidden rounded-2xl border border-warm bg-white shadow-card">
          <div class="flex items-center justify-between gap-2 border-b border-warm/70 px-4 py-3">
            <div class="min-w-0">
              <h2 class="truncate text-sm font-bold text-forest-dark">{{ b.name }}</h2>
              <p class="text-[11px] text-forest-muted">{{ b.staff.length }} {{ t('staff') }}</p>
            </div>
            <span v-if="!b.is_active" class="rounded-full bg-stone-200 px-2 py-0.5 text-[9px] font-bold uppercase text-stone-500">{{ t('Inactive') }}</span>
          </div>

          <p v-if="!b.staff.length" class="px-4 py-3 text-[13px] text-forest-muted">
            {{ t('No staff on this branch yet.') }}
          </p>

          <ul v-else class="divide-y divide-warm/70">
            <li v-for="s in b.staff" :key="s.id" class="px-4 py-3">
              <div class="flex items-start justify-between gap-3">
                <div class="flex min-w-0 items-start gap-2.5">
                  <span class="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-forest/10 text-forest">
                    <UserRound class="h-4 w-4" />
                  </span>
                  <div class="min-w-0">
                    <p class="truncate text-sm font-bold text-forest-dark">{{ s.name }}</p>
                    <p class="truncate text-[12px] text-forest-muted">{{ s.email }}</p>
                    <div class="mt-1 flex flex-wrap items-center gap-1">
                      <span class="rounded-full bg-sky-100 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-sky-700">{{ t('Staff') }}</span>
                      <span
                        class="truncate rounded-full px-2 py-0.5 text-[10px] font-bold"
                        :class="s.branch_is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-stone-200 text-stone-600'"
                      >
                        {{ s.branch_is_active
                          ? t('Active branch: {name}', { name: s.branch_name })
                          : t('Inactive branch: {name}', { name: s.branch_name }) }}
                      </span>
                    </div>
                  </div>
                </div>
                <div class="flex shrink-0 items-center gap-1.5">
                  <button class="tap-target grid place-items-center text-forest-muted hover:text-forest" :aria-label="t('Edit')" @click="openForm(s)">
                    <Pencil class="h-4 w-4" />
                  </button>
                  <button class="tap-target grid place-items-center text-stone-300 hover:text-red-600" :aria-label="t('Remove')" @click="remove(s)">
                    <Trash2 class="h-4 w-4" />
                  </button>
                </div>
              </div>

              <div class="mt-2 flex items-center gap-2 rounded-xl bg-cream px-3 py-2">
                <span class="text-[10px] font-bold uppercase tracking-wide text-forest-muted">{{ t('Password') }}</span>
                <span class="min-w-0 flex-1 truncate font-mono text-[13px] text-forest-dark">
                  {{ revealed[s.id] ? (s.password || '—') : '••••••••' }}
                </span>
                <button class="tap-target grid place-items-center text-forest-muted hover:text-forest" :aria-label="revealed[s.id] ? t('Hide password') : t('Show password')" @click="toggle(s.id)">
                  <EyeOff v-if="revealed[s.id]" class="h-4 w-4" />
                  <Eye v-else class="h-4 w-4" />
                </button>
              </div>
            </li>
          </ul>
        </section>
      </div>
    </div>

    <Sheet :open="showForm" :title="editing ? t('Edit staff') : t('Add staff')" :action-label="saving ? t('Saving…') : t('Save')" :action-disabled="saving" @close="showForm = false" @submit="save">
      <FormErrors :errors="errors" />
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Name') }}</label>
      <input class="input mb-3" v-model="form.name" :placeholder="t('e.g. Aling Rosa')" />
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Email') }}</label>
      <input class="input mb-3" type="email" v-model="form.email" :placeholder="'cashier' + '@' + 'example.com'" />
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Password') }}</label>
      <input class="input mb-1" type="text" v-model="form.password" :placeholder="editing ? t('Leave blank to keep the current password.') : t('At least 6 characters')" />
      <p class="mb-3 text-[11px] text-forest-muted">{{ t('Visible to you so you can hand the login to your staff.') }}</p>
      <label class="mb-1 block text-xs font-semibold text-forest-muted">{{ t('Branch') }}</label>
      <select class="input mb-3" v-model="form.branch_id">
        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}{{ b.is_active ? '' : ' (' + t('Inactive') + ')' }}</option>
      </select>
    </Sheet>

    <ConfirmDialog
      :open="!!pending"
      :title="pending?.title"
      :message="pending?.message"
      :confirm-label="pending?.confirmLabel"
      :danger="pending?.danger ?? true"
      @confirm="runPending"
      @cancel="pending = null"
    />
  </AppLayout>
</template>
