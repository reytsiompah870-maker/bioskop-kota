<?php
require_once __DIR__ . "/config/koneksi.php";

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $username = trim($_POST["username"] ?? "");
    $password = $_POST["password"] ?? "";

    if ($username === "" || $password === "") {
        $error = "Username dan password wajib diisi.";
    } else {
        $stmt = mysqli_prepare($conn, "SELECT id, nama_lengkap, username, password, role, koin_demo FROM users WHERE username = ?");
        mysqli_stmt_bind_param($stmt, "s", $username);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $userData = mysqli_fetch_assoc($res);

        if ($userData && password_verify($password, $userData["password"])) {
            session_regenerate_id(true);
            $_SESSION["user_id"]      = $userData["id"];
            $_SESSION["nama_lengkap"] = $userData["nama_lengkap"];
            $_SESSION["username"]     = $userData["username"];
            $_SESSION["role"]         = $userData["role"];

            header("Location: index.php");
            exit;
        } else {
            $error = "Username atau password salah. Pastikan sudah mendaftar akun terlebih dahulu.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - CINEPLEX</title>
    <link rel="stylesheet" href="uts.css?v=3">
</head>
<body class="cinema-auth-bg">
<div class="auth-box">
    <div class="brand-tag">CINEPLEX • AKSES MASUK</div>
    <h1>Login Bioskop</h1>
    <p class="auth-sub">Masuk untuk membeli tiket dengan Koin Demo atau memantau penjualan.</p>

    <?php if ($error): ?>
        <div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <form method="POST" class="form-stack">
        <div class="field">
            <label for="username">Username</label>
            <input type="text" id="username" name="username" placeholder="Masukkan username" value="<?php echo htmlspecialchars($_POST["username"] ?? ""); ?>" required autofocus>
        </div>

        <div class="field">
            <label for="login-pass">Password</label>
            <div class="pass-wrap">
                <input type="password" id="login-pass" name="password" placeholder="Masukkan password" required>
                <button type="button" class="eye-btn" data-target="login-pass">Lihat</button>
            </div>
        </div>

        <button type="submit" class="btn btn-crimson btn-full">Masuk ke Bioskop</button>
    </form>

    <div class="auth-foot">
        <span>Belum punya akun? <a href="register.php">Daftar dulu di sini</a></span>
        <a href="index.php">← Lanjut lihat jadwal tanpa login</a>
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