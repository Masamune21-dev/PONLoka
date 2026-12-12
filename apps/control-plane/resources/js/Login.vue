<script setup lang="ts">
import { ref } from "vue";
import { useForm } from "@inertiajs/vue3";
import { ArrowRight, Eye, EyeOff, LockKeyhole, Mail } from "@lucide/vue";
import Brand from "./Brand.vue";
const form = useForm({ email: "", password: "" });
const visible = ref(false);
const en = document.documentElement.lang === "en";
</script>
<template>
    <main class="login">
        <div class="login-frame">
            <section class="intro">
                <a href="/" aria-label="PONLoka"><Brand /></a>
                <div class="message">
                    <div class="headline">
                        {{ en ? "Network operations" : "Operasi jaringan"
                        }}<br /><span>{{
                            en ? "in one place." : "dalam satu tampilan."
                        }}</span>
                    </div>
                    <p>
                        {{
                            en
                                ? "Monitor OLTs, find ONUs and trace signal loss."
                                : "Pantau OLT, temukan ONU, dan telusuri gangguan sinyal."
                        }}
                    </p>
                </div>
                <svg
                    class="fiber"
                    aria-hidden="true"
                    viewBox="0 -30 720 390"
                    fill="none"
                >
                    <defs>
                        <pattern
                            id="grid"
                            width="24"
                            height="24"
                            patternUnits="userSpaceOnUse"
                        >
                            <circle cx="1" cy="1" r="1" fill="#405974" />
                        </pattern>
                    </defs>
                    <rect y="-30" width="720" height="390" fill="url(#grid)" />
                    <g
                        v-for="i in 13"
                        :key="i"
                        :transform="'translate(0,' + (i - 7) * 6 + ')'"
                        stroke-width="1.5"
                        :stroke="i < 7 ? '#5ce5d0' : '#659fff'"
                    >
                        <path
                            :d="'M-10 210H120 Q155 210 180 185 L245 120 Q265 100 300 100 H390 Q420 100 450 130 L510 190 Q530 210 560 210 H750'"
                            :opacity="1 - Math.abs(i - 7) * 0.105"
                        />
                        <path
                            v-if="i < 7"
                            d="M290 100H350 Q380 100 410 70 L440 40 Q460 20 500 20H750"
                            opacity=".55"
                        />
                        <path
                            v-else
                            d="M-10 210H250Q280 210 300 230L350 280Q370 300 400 300H750"
                            opacity=".55"
                        />
                    </g>
                    <g
                        v-for="[x, y] in [
                            [110, 210],
                            [310, 100],
                            [560, 210],
                            [460, 300],
                        ]"
                        :key="x"
                        :transform="'translate(' + x + ',' + y + ')'"
                    >
                        <circle
                            r="14"
                            fill="#102440"
                            stroke="#91efe8"
                            stroke-width="2"
                        />
                        <circle r="5" fill="#91efe8" />
                    </g>
                </svg>
            </section>
            <section class="signin">
                <form
                    @submit.prevent="
                        form.post('/login', {
                            onFinish: () => form.reset('password'),
                        })
                    "
                >
                    <div class="form-title">
                        <h1>{{ en ? "Operator sign in" : "Masuk ke NMS" }}</h1>
                        <p>
                            {{
                                en
                                    ? "Use your operator account to continue."
                                    : "Gunakan akun operator untuk melanjutkan."
                            }}
                        </p>
                    </div>
                    <div>
                        <label for="email">Email</label>
                        <div class="field">
                            <Mail /><input
                                id="email"
                                type="email"
                                v-model="form.email"
                                autocomplete="username"
                                placeholder="nama@perusahaan.id"
                                required
                            />
                        </div>
                    </div>
                    <div>
                        <label for="password">{{
                            en ? "Password" : "Kata sandi"
                        }}</label>
                        <div class="field">
                            <LockKeyhole /><input
                                id="password"
                                :type="visible ? 'text' : 'password'"
                                autocomplete="current-password"
                                v-model="form.password"
                                placeholder="••••••••"
                                required
                            /><button
                                type="button"
                                @click="visible = !visible"
                                :aria-label="
                                    en
                                        ? 'Show password'
                                        : 'Tampilkan kata sandi'
                                "
                                :aria-pressed="visible"
                            >
                                <component :is="visible ? EyeOff : Eye" />
                            </button>
                        </div>
                    </div>
                    <p class="bad" v-if="form.hasErrors" role="alert">
                        {{
                            en
                                ? "Check your email and password."
                                : "Periksa email dan kata sandi."
                        }}
                    </p>
                    <button class="primary" :disabled="form.processing">
                        {{ en ? "Sign in" : "Masuk" }} <ArrowRight />
                    </button>
                </form>
            </section>
        </div>
    </main>
</template>
<style scoped>
.login {
    min-height: 100vh;
    min-height: 100svh;
    display: grid;
    place-items: center;
    padding: clamp(24px, 5vw, 80px);
    background:
        radial-gradient(ellipse at 16% 15%, #123452, transparent 60%),
        radial-gradient(ellipse at 90% 95%, #0b2b3b, transparent 52%), #061324;
}
.login-frame {
    width: min(100%, 1040px);
    display: grid;
    grid-template-columns: 1.08fr 1fr;
    overflow: hidden;
    border-radius: 20px;
    box-shadow:
        0 32px 80px #0004,
        0 0 0 1px #a7d7ff30;
}
.intro {
    position: relative;
    isolation: isolate;
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    background: linear-gradient(145deg, #102542, #0a1c33 65%, #0e3246);
    color: white;
    padding: clamp(36px, 4vw, 56px);
    padding-bottom: clamp(165px, 17vw, 213px);
    gap: 48px;
}
.intro a:hover {
    text-decoration: none;
}
.intro :deep(.brand) {
    font-size: 23px;
    letter-spacing: -0.8px;
    gap: 9px;
}
.message .headline {
    font-size: clamp(31px, 3.35vw, 46px);
    font-weight: 600;
    letter-spacing: -0.045em;
    line-height: 1.13;
}
.message .headline span {
    color: #73ead8;
}
.message p {
    color: #bfd3e8;
    max-width: 36ch;
    margin-top: 16px;
    text-wrap: balance;
    font-size: 16px;
    line-height: 1.6;
}
.fiber {
    position: absolute;
    z-index: -1;
    width: 100%;
    height: auto;
    top: calc(100% - clamp(165px, 17vw, 213px));
    left: 0;
    mask-image: linear-gradient(transparent, #000 30%);
}
.signin {
    min-width: 0;
    display: grid;
    align-content: center;
    padding: clamp(36px, 4.5vw, 60px);
    background: var(--paper);
    color: var(--text);
}
.signin form {
    display: grid;
    gap: 20px;
    grid-template-columns: minmax(0, 1fr);
}
.form-title {
    margin-bottom: 8px;
}
.form-title h1 {
    font-size: 28px;
    letter-spacing: -0.8px;
    line-height: 1.25;
}
.form-title p {
    color: var(--muted);
    margin-top: 7px;
}
.signin label {
    font-weight: 600;
}
.field {
    position: relative;
    color: var(--muted);
    margin-top: 7px;
}
.field > svg {
    position: absolute;
    left: 14px;
    top: 50%;
    transform: translateY(-50%);
    pointer-events: none;
}
.field input {
    width: 100%;
    height: 46px;
    border-radius: 8px;
    color: var(--text);
    padding-inline: 42px;
    font-size: 15px;
}
.field input[type="email"] {
    padding-right: 14px;
}
.field button {
    position: absolute;
    right: 1px;
    top: 1px;
    height: 44px;
    width: 44px;
    background: transparent;
    border: 0;
    color: var(--muted);
}
.field button:hover {
    color: var(--accent);
}
.signin .primary {
    margin-top: 6px;
    height: 46px;
    border-radius: 8px;
    font-size: 15px;
}
@media (max-width: 860px) {
    .login {
        padding: 24px 16px;
    }
    .login-frame {
        width: min(100%, 432px);
        grid-template-columns: minmax(0, 1fr);
        border-radius: 16px;
    }
    .intro {
        padding: 24px clamp(20px, 6vw, 36px);
        overflow: hidden;
    }
    .message {
        display: none;
    }
    .fiber {
        width: 55%;
        left: auto;
        right: -4%;
        top: auto;
        bottom: -40%;
        mask-image: linear-gradient(90deg, transparent, #000 58%);
    }
    .signin {
        padding: clamp(24px, 7vw, 36px) clamp(20px, 6vw, 36px);
    }
    .field input {
        font-size: 16px;
    }
    .form-title h1 {
        font-size: 24px;
    }
}
@media (max-height: 650px) and (min-width: 861px) {
    .login {
        padding-block: 20px;
    }
    .intro {
        gap: 32px;
        padding-bottom: 154px;
    }
    .fiber {
        top: calc(100% - 154px);
    }
    .signin {
        padding-block: 32px;
    }
}
</style>
