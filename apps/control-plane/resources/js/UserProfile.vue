<script setup lang="ts">
import { computed } from "vue";

const props = defineProps<{
    profile: { name: string; role: string | null };
    en: boolean;
}>();
const initials = computed(() => {
    const words = props.profile.name.trim().split(/\s+/);
    const first = words[0];
    const last = words.length > 1 ? words[words.length - 1] : "";
    return (
        (Array.from(first)[0] ?? "") + (Array.from(last)[0] ?? "")
    ).toUpperCase();
});
const role = computed(
    () => props.profile.role || (props.en ? "User" : "Pengguna"),
);
</script>

<template>
    <div class="user-profile" :title="profile.name + ' · ' + role">
        <span class="avatar" aria-hidden="true">{{ initials }}</span>
        <div class="account-text">
            <strong>{{ profile.name }}</strong>
            <small>{{ role }}</small>
        </div>
    </div>
</template>

<style scoped>
.avatar {
    display: grid;
    place-items: center;
    flex: none;
    width: 36px;
    height: 36px;
    border-radius: 50%;
    background: #164352;
    color: #89f3de;
    font-size: 13px;
    font-weight: 600;
}
.account-text {
    min-width: 0;
}
strong,
small {
    display: block;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
small {
    font-size: 12px;
}
</style>
