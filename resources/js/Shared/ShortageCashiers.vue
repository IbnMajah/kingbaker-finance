<template>
  <div>
    <label class="mb-2 block text-sm font-medium text-gray-700">
      Cashiers for this shortage
    </label>
    <div
      class="max-h-48 space-y-2 overflow-y-auto rounded-md border bg-white p-3"
      :class="error ? 'border-red-300' : 'border-gray-300'"
    >
      <p v-if="!cashiers.length" class="text-sm text-gray-500">
        No cashiers are available from HR.
      </p>
      <label v-for="cashier in cashiers" :key="cashier.id" class="flex items-center gap-2 text-sm text-gray-800">
        <input
          type="checkbox"
          class="rounded border-gray-300 text-brand-600 focus:ring-brand-500"
          :checked="isSelected(cashier.id)"
          :disabled="locked"
          @change="toggle(cashier.id)"
        />
        <span>
          {{ cashier.name }}<template v-if="cashier.employee_id"> ({{ cashier.employee_id }})</template>
        </span>
      </label>
    </div>
    <p v-if="error" class="mt-1 text-sm text-red-600">{{ error }}</p>
    <p v-else class="mt-1 text-sm text-gray-500">
      The list is the current cashiers from HR. The shortage is divided equally.
    </p>
    <ul v-if="shares.length" class="mt-3 space-y-1 text-sm text-gray-700">
      <li v-for="share in shares" :key="share.id">{{ share.name }} — D{{ share.amount }}</li>
    </ul>
  </div>
</template>

<script>
import { splitShortage } from '@/Utils/shortageSplit.js'

export default {
  props: {
    modelValue: { type: Array, default: () => [] },
    cashiers: { type: Array, default: () => [] },
    amount: { type: [Number, String], default: 0 },
    error: { type: String, default: '' },
    locked: { type: Boolean, default: false },
  },
  emits: ['update:modelValue'],
  computed: {
    shares() {
      const selected = this.modelValue
        .map(id => this.cashiers.find(cashier => String(cashier.id) === String(id)))
        .filter(Boolean)

      if (!selected.length) {
        return []
      }

      const amounts = splitShortage(this.amount, selected.length)

      return selected.map((cashier, index) => ({
        id: cashier.id,
        name: cashier.name,
        amount: amounts[index].toFixed(2),
      }))
    },
  },
  methods: {
    isSelected(id) {
      return this.modelValue.some(value => String(value) === String(id))
    },
    toggle(id) {
      if (this.locked) {
        return
      }

      const next = this.isSelected(id)
        ? this.modelValue.filter(value => String(value) !== String(id))
        : [...this.modelValue, id]

      this.$emit('update:modelValue', next)
    },
  },
}
</script>
