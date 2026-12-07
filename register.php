<?php
require_once __DIR__ . "/config/koneksi.php";

$error = "";
$sukses = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $nama_lengkap = trim($_POST["nama_lengkap"] ?? "");
    $username     = trim($_POST["username"] ?? "");
    $password     = $_POST["password"] ?? "";
    $konfirmasi   = $_POST["konfirmasi_password"] ?? "";
    $role         = $_POST["role"] ?? "user";

    if (!in_array($role, ["user", "admin"], true)) {
        $role = "user";
    }

    $koin_awal = ($role === "user") ? 100000 : 0;

    if ($nama_lengkap === "" || $username === "" || $password === "") {
        $error = "Semua field wajib diisi.";
    } elseif (!preg_match('/^[a-zA-Z0-9_]{3,30}$/', $username)) {
        $error = "Username hanya boleh berisi huruf, angka, atau underscore (3–30 karakter).";
    } elseif (strlen($password) < 6) {
        $error = "Password minimal 6 karakter.";
    } elseif ($password !== $konfirmasi) {
        $error = "Konfirmasi password tidak cocok.";
    } else {
        $cek = mysqli_prepare($conn, "SELECT id FROM users WHERE username = ?");
        mysqli_stmt_bind_param($cek, "s", $username);
        mysqli_stmt_execute($cek);
        $resCek = mysqli_stmt_get_result($cek);

        if (mysqli_num_rows($resCek) > 0) {
            $error = "Username sudah terdaftar. Silakan gunakan username lain.";
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $stmt = mysqli_prepare($conn, "INSERT INTO users (nama_lengkap, username, password, role, koin_demo) VALUES (?, ?, ?, ?, ?)");
            mysqli_stmt_bind_param($stmt, "ssssi", $nama_lengkap, $username, $hash, $role, $koin_awal);

            if (mysqli_stmt_execute($stmt)) {
                $sukses = "Pendaftaran berhasil! Akun " . strtoupper($role) . " siap digunakan.";
            } else {
                $error = "Gagal mendaftar ke database.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Daftar Akun - CINEPLEX</title>
    <link rel="stylesheet" href="uts.css?v=3">
</head>
<body class="cinema-auth-bg">
<div class="auth-box">
    <div class="brand-tag">CINEPLEX • DAFTAR MEMBER &amp; STAFF</div>
    <h1>Buat Akun Bioskop</h1>
    <p class="auth-sub">Daftar terlebih dahulu untuk memesan tiket (saldo koin demo) atau mengelola box office.</p>

    <?php if ($error): ?>
        <div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <?php if ($sukses): ?>
        <div class="alert alert-success">
            <?php echo htmlspecialchars($sukses); ?>
            <div style="margin-top:8px;">
                <a href="login.php" class="accent-link">Lanjut ke Halaman Login →</a>
            </div>
        </div>
    <?php endif; ?>

    <form method="POST" class="form-stack">
        <div class="field">
            <label for="nama_lengkap">Nama Lengkap</label>
            <input type="text" id="nama_lengkap" name="nama_lengkap" placeholder="Contoh: Raymunde Pedro" value="<?php echo htmlspecialchars($_POST["nama_lengkap"] ?? ""); ?>" required>
        </div>

        <div class="field">
            <label for="username">Username</label>
            <input type="text" id="username" name="username" placeholder="Contoh: rey_cinema" value="<?php echo htmlspecialchars($_POST["username"] ?? ""); ?>" required>
        </div>

        <div class="field">
            <label for="role">Tipe Akun</label>
            <select id="role" name="role">
                <option value="user" <?php echo (($_POST["role"] ?? "user") === "user") ? "selected" : ""; ?>>Pembeli / User (Bonus 100.000 Koin Demo)</option>
                <option value="admin" <?php echo (($_POST["role"] ?? "") === "admin") ? "selected" : ""; ?>>Penjual / Admin (Kelola Film &amp; Lihat Pembelian)</option>
            </select>
        </div>

        <div class="field">
            <label for="reg-pass">Password</label>
            <div class="pass-wrap">
                <input type="password" id="reg-pass" name="password" placeholder="Minimal 6 karakter" required>
                <button type="button" class="eye-btn" data-target="reg-pass">Lihat</button>
            </div>
        </div>

        <div class="field">
            <label for="reg-confirm">Konfirmasi Password</label>
            <div class="pass-wrap">
                <input type="password" id="reg-confirm" name="konfirmasi_password" placeholder="Ulangi password" required>
                <button type="button" class="eye-btn" data-target="reg-confirm">Lihat</button>
            </div>
        </div>

        <button type="submit" class="btn btn-crimson btn-full">Daftar Sekarang</button>
    </form>

    <div class="auth-foot">
        <span>Sudah punya akun? <a href="login.php">Login di sini</a></span>
        <a href="index.php">← Kembali ke Desktop Bioskop tanpa login</a>
    </div>
</div>

<script>
document.querySelectorAll(".eye-btn").forEach((btn) => {
    btn.addEventListener("click", () => {
        const el = document.getElementById(btn.dataset.target);
        if (!el) return;
        const hidden = el.type === "password";
        el.type = hidden ? "text" : "password";
        btn.textContent = hidden ? "Sembunyi" : "Lihat";
    });
});
</script>
</body>
</html>