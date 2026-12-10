// Konfigurasi Firebase dimuat dari endpoint server (.env) agar tidak ada API key hardcoded di kode/repositori
import { initializeApp } from "https://www.gstatic.com/firebasejs/10.14.1/firebase-app.js";
import { getAuth, GoogleAuthProvider } from "https://www.gstatic.com/firebasejs/10.14.1/firebase-auth.js";
import { firebaseRuntimeConfig } from "../firebase-config.php";

export const firebaseConfig = firebaseRuntimeConfig;

const app = initializeApp(firebaseConfig);
export const auth = getAuth(app);
auth.languageCode = "id";

export const googleProvider = new GoogleAuthProvider();
googleProvider.setCustomParameters({ prompt: "select_account" });
