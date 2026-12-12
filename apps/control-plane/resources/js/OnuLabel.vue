<script setup lang="ts">
import { notify } from "./feedback";
import { ref } from "vue";
import { useForm } from "@inertiajs/vue3";
import { Pencil } from "@lucide/vue";
export type Identity = {
    serial: string;
    name: string | null;
    description: string | null;
    label_revision: number;
};
const p = defineProps<{
    identity: Identity;
    editable: boolean;
    endpoint: string;
    en: boolean;
}>();
const emit = defineEmits<{ done: [] }>();
defineExpose({ edit });
const editing = ref(false);
const form = useForm({ name: "", description: "", label_revision: 0 });
function edit() {
    form.clearErrors();
    form.name = p.identity.name ?? "";
    form.description = p.identity.description ?? "";
    form.label_revision = p.identity.label_revision;
    editing.value = true;
}
function save() {
    form.patch(p.endpoint, {
        preserveScroll: true,
        onSuccess: () => {
            editing.value = false;
            notify(
                p.en
                    ? "ONU label saved in NMS."
                    : "Nama dan deskripsi ONU disimpan di NMS.",
            );
            emit("done");
        },
    });
}
</script>
<template>
    <div class="onu-label">
        <form v-if="editing && editable" @submit.prevent="save">
            <label
                >{{ en ? "Name" : "Nama"
                }}<input v-model="form.name" maxlength="100"
            /></label>
            <label
                >{{ en ? "Description" : "Deskripsi"
                }}<textarea
                    v-model="form.description"
                    maxlength="255"
                    rows="2"
                ></textarea>
            </label>
            <small>{{
                en ? "Saved in NMS only." : "Disimpan hanya di NMS."
            }}</small>
            <p v-if="form.hasErrors" role="alert" class="bad">
                {{
                    form.errors.label_revision
                        ? en
                            ? "Another operator updated this ONU. Cancel and reopen the editor."
                            : "Data sudah berubah. Batalkan lalu buka kembali formulir."
                        : en
                          ? "Check both fields."
                          : "Periksa kedua isian."
                }}
            </p>
            <div>
                <button class="primary" :disabled="form.processing">
                    {{ en ? "Save" : "Simpan" }}</button><button
                    type="button"
                    :disabled="form.processing"
                    @click="
                        editing = false;
                        emit('done');
                    "
                >
                    {{ en ? "Cancel" : "Batal" }}
                </button>
            </div>
        </form>
        <div v-else class="label-row">
            <div>
                <small>{{
                    en ? "Name / Description" : "Nama / Deskripsi"
                }}</small><strong>{{ identity.name || "—" }}</strong
                ><span>{{ identity.description || "—" }}</span>
            </div>
            <button v-if="editable" @click="edit">
                <Pencil />{{ en ? "Edit" : "Ubah" }}
            </button>
        </div>
    </div>
</template>
<style scoped>
.onu-label {
    padding: 14px 16px;
    background: var(--soft);
    overflow-wrap: anywhere;
}
.label-row {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    align-items: center;
}
.label-row button {
    flex: none;
}
strong {
    display: block;
    font-size: 18px;
}
span {
    white-space: pre-wrap;
}
small {
    color: var(--muted);
}
form,
label {
    display: grid;
    gap: 7px;
}
textarea {
    padding: 8px 12px;
    background: var(--bg);
    border-radius: 10px;
    border: 1px solid var(--border);
    resize: vertical;
}
form div {
    display: flex;
    gap: 8px;
}
form p.bad {
    padding: 0;
    color: var(--red);
}
</style>
