<?php
require_once __DIR__ . "/config/koneksi.php";

$role         = $_SESSION["role"] ?? "guest"; // guest | user | admin
$userId       = (int) ($_SESSION["user_id"] ?? 0);
$displayName  = $_SESSION["nama_lengkap"] ?? ($_SESSION["username"] ?? "Pengunjung");
$pesan_notif  = "";
$pesan_error  = "";
$tiket_terbit = null;

// --- PENCARIAN & FILTER FILM ---
$cari_film    = trim($_GET["cari"] ?? "");
$filter_genre = trim($_GET["genre"] ?? "");

// --- TOP UP SALDO DEMO RUPIAH (USER) ---
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["aksi"] ?? "") === "topup_koin") {
    if ($role !== "user" || $userId <= 0) {
        $pesan_error = "Silakan login sebagai Pembeli / User untuk top up Saldo Demo.";
    } else {
        $nominal = (int) ($_POST["nominal_topup"] ?? 0);
        if (!in_array($nominal, [50000, 100000, 250000], true)) {
            $pesan_error = "Nominal top up tidak valid.";
        } else {
            $stmt = mysqli_prepare($conn, "UPDATE users SET koin_demo = koin_demo + ? WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "ii", $nominal, $userId);
            if (mysqli_stmt_execute($stmt)) {
                $pesan_notif = "Top up +Rp " . number_format($nominal, 0, ",", ".") . " (simulasi uang demo) berhasil.";
            } else {
                $pesan_error = "Gagal melakukan top up saldo demo.";
            }
        }
    }
}

// --- BELI TIKET DENGAN PILIH KURSI & TERBITKAN TIKET KASIR (USER) ---
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["aksi"] ?? "") === "beli_tiket") {
    if ($role !== "user" || $userId <= 0) {
        $pesan_error = "Silakan login sebagai Pembeli / User untuk membeli tiket.";
    } else {
        $filmId     = (int) ($_POST["film_id"] ?? 0);
        $kursi_raw  = trim($_POST["kursi_terpilih"] ?? "");
        $kursi_list = array_values(array_filter(array_map("trim", explode(",", $kursi_raw))));
        $kursi_list = array_unique($kursi_list);

        // Validasi format kursi A1-E8
        $kursi_valid = [];
        foreach ($kursi_list as $k) {
            if (preg_match('/^[A-E][1-8]$/', $k)) {
                $kursi_valid[] = $k;
            }
        }

        $jumlah = count($kursi_valid);

        $stmtFilm = mysqli_prepare($conn, "SELECT id, judul, harga FROM film_tiket WHERE id = ?");
        mysqli_stmt_bind_param($stmtFilm, "i", $filmId);
        mysqli_stmt_execute($stmtFilm);
        $filmData = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtFilm));

        $stmtUser = mysqli_prepare($conn, "SELECT koin_demo FROM users WHERE id = ?");
        mysqli_stmt_bind_param($stmtUser, "i", $userId);
        mysqli_stmt_execute($stmtUser);
        $userRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtUser));

        // Cek kursi yang sudah terisi pada film ini
        $terisi_db = [];
        $qBooked = mysqli_prepare($conn, "SELECT kursi FROM transaksi_tiket WHERE film_id = ?");
        mysqli_stmt_bind_param($qBooked, "i", $filmId);
        mysqli_stmt_execute($qBooked);
        $resBooked = mysqli_stmt_get_result($qBooked);
        while ($bRow = mysqli_fetch_assoc($resBooked)) {
            foreach (explode(",", (string) $bRow["kursi"]) as $bk) {
                $bk = trim($bk);
                if ($bk !== "") $terisi_db[] = $bk;
            }
        }
        $bentrok = array_intersect($kursi_valid, $terisi_db);

        if (!$filmData || !$userRow) {
            $pesan_error = "Data film atau akun tidak ditemukan.";
        } elseif ($jumlah < 1) {
            $pesan_error = "Silakan pilih minimal 1 kursi terlebih dahulu sebelum membeli tiket.";
        } elseif (!empty($bentrok)) {
            $pesan_error = "Kursi " . implode(", ", $bentrok) . " sudah terisi. Silakan pilih kursi lain.";
        } else {
            $totalBayar = (int) $filmData["harga"] * $jumlah;
            $saldoDemo  = (int) $userRow["koin_demo"];

            if ($saldoDemo < $totalBayar) {
                $pesan_error = "Saldo Demo tidak cukup. Butuh Rp " . number_format($totalBayar, 0, ",", ".") . " untuk $jumlah kursi, saldo kamu Rp " . number_format($saldoDemo, 0, ",", ".") . ".";
            } else {
                $kursi_teks = implode(", ", $kursi_valid);
                $kode_tiket = "TIX-" . date("ymd") . "-" . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));

                mysqli_begin_transaction($conn);
                try {
                    $u1 = mysqli_prepare($conn, "UPDATE users SET koin_demo = koin_demo - ? WHERE id = ?");
                    mysqli_stmt_bind_param($u1, "ii", $totalBayar, $userId);
                    mysqli_stmt_execute($u1);

                    $u2 = mysqli_prepare($conn, "UPDATE film_tiket SET penonton = penonton + ? WHERE id = ?");
                    mysqli_stmt_bind_param($u2, "ii", $jumlah, $filmId);
                    mysqli_stmt_execute($u2);

                    $metode = "Saldo Demo (Simulasi Rp)";
                    $ins = mysqli_prepare($conn, "INSERT INTO transaksi_tiket (kode_tiket, user_id, film_id, jumlah_tiket, kursi, total_bayar, metode_bayar) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    mysqli_stmt_bind_param($ins, "siiisis", $kode_tiket, $userId, $filmId, $jumlah, $kursi_teks, $totalBayar, $metode);
                    mysqli_stmt_execute($ins);

                    mysqli_commit($conn);
                    $pesan_notif = "Pembayaran demo berhasil! Tiket terbit dengan kode $kode_tiket (Kursi: $kursi_teks).";
                    $tiket_terbit = [
                        "kode_tiket"   => $kode_tiket,
                        "pembeli"      => $displayName,
                        "judul"        => $filmData["judul"],
                        "kursi"        => $kursi_teks,
                        "jumlah_tiket" => $jumlah,
                        "total_bayar"  => $totalBayar,
                        "waktu"        => date("Y-m-d H:i:s")
                    ];
                } catch (Exception $e) {
                    mysqli_rollback($conn);
                    $pesan_error = "Transaksi gagal diproses.";
                }
            }
        }
    }
}

// --- AKSI ADMIN / PENJUAL: TAMBAH FILM ---
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["aksi"] ?? "") === "tambah_film") {
    if ($role !== "admin") {
        $pesan_error = "Akses ditolak. Hanya Admin / Penjual yang dapat menambah film.";
    } else {
        $judul    = trim($_POST["judul"] ?? "");
        $genre    = trim($_POST["genre"] ?? "");
        $poster   = trim($_POST["poster"] ?? "img/default-poster.svg");
        $harga    = (int) ($_POST["harga"] ?? -1);
        $penonton = (int) ($_POST["penonton"] ?? -1);

        if (!str_starts_with($poster, "img/")) {
            $poster = "img/" . basename($poster);
        }
        if ($poster === "img/" || !file_exists(__DIR__ . "/" . $poster)) {
            $poster = "img/default-poster.svg";
        }

        if ($judul === "" || $genre === "" || $harga < 0 || $penonton < 0) {
            $pesan_error = "Input film tidak valid.";
        } else {
            $stmt = mysqli_prepare($conn, "INSERT INTO film_tiket (judul, genre, poster, harga, penonton) VALUES (?, ?, ?, ?, ?)");
            mysqli_stmt_bind_param($stmt, "sssii", $judul, $genre, $poster, $harga, $penonton);
            if (mysqli_stmt_execute($stmt)) {
                $pesan_notif = "Film \"$judul\" berhasil ditambahkan.";
            } else {
                $pesan_error = "Gagal menyimpan film baru.";
            }
        }
    }
}

// --- AKSI ADMIN / PENJUAL: UPDATE HARGA & PENONTON ---
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["aksi"] ?? "") === "update_film") {
    if ($role !== "admin") {
        $pesan_error = "Akses ditolak.";
    } else {
        $id       = (int) ($_POST["id"] ?? 0);
        $harga    = (int) ($_POST["harga"] ?? -1);
        $penonton = (int) ($_POST["penonton"] ?? -1);

        if ($id <= 0 || $harga < 0 || $penonton < 0) {
            $pesan_error = "Nilai harga atau penonton tidak boleh negatif.";
        } else {
            $stmt = mysqli_prepare($conn, "UPDATE film_tiket SET harga = ?, penonton = ? WHERE id = ?");
            mysqli_stmt_bind_param($stmt, "iii", $harga, $penonton, $id);
            if (mysqli_stmt_execute($stmt)) {
                $pesan_notif = "Data film berhasil diperbarui.";
            } else {
                $pesan_error = "Gagal memperbarui data film.";
            }
        }
    }
}

// --- AKSI ADMIN / PENJUAL: HAPUS FILM ---
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["aksi"] ?? "") === "hapus_film") {
    if ($role !== "admin") {
        $pesan_error = "Akses ditolak.";
    } else {
        $id = (int) ($_POST["id"] ?? 0);
        $stmt = mysqli_prepare($conn, "DELETE FROM film_tiket WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $id);
        if (mysqli_stmt_execute($stmt)) {
            $pesan_notif = "Film dihapus.";
        } else {
            $pesan_error = "Gagal menghapus film.";
        }
    }
}

// --- SALDO DEMO RUPIAH USER AKTIF ---
$saldo_user = 0;
if ($role === "user" && $userId > 0) {
    $qSaldo = mysqli_prepare($conn, "SELECT koin_demo FROM users WHERE id = ?");
    mysqli_stmt_bind_param($qSaldo, "i", $userId);
    mysqli_stmt_execute($qSaldo);
    $rSaldo = mysqli_fetch_assoc(mysqli_stmt_get_result($qSaldo));
    $saldo_user = (int) ($rSaldo["koin_demo"] ?? 0);
}

// --- AMBIL KURSI TERISI PER FILM ---
$kursi_terisi_map = [];
$resAllBooked = mysqli_query($conn, "SELECT film_id, kursi FROM transaksi_tiket");
if ($resAllBooked) {
    while ($bkRow = mysqli_fetch_assoc($resAllBooked)) {
        $fid = (int) $bkRow["film_id"];
        if (!isset($kursi_terisi_map[$fid])) $kursi_terisi_map[$fid] = [];
        foreach (explode(",", (string) $bkRow["kursi"]) as $kItem) {
            $kItem = trim($kItem);
            if ($kItem !== "") $kursi_terisi_map[$fid][] = $kItem;
        }
    }
}

// --- AMBIL SEMUA DATA FILM ---
$semua_film = [];
$genre_list = [];
$queryAll = mysqli_query($conn, "SELECT id, judul, genre, poster, harga, penonton FROM film_tiket ORDER BY id ASC");
if ($queryAll) {
    while ($row = mysqli_fetch_assoc($queryAll)) {
        $row["poster"] = (!empty($row["poster"]) && file_exists(__DIR__ . "/" . $row["poster"]))
            ? $row["poster"]
            : "img/default-poster.svg";
        $row["booked_seats"] = array_values(array_unique($kursi_terisi_map[(int) $row["id"]] ?? []));
        $semua_film[] = $row;
        if (!in_array($row["genre"], $genre_list, true)) {
            $genre_list[] = $row["genre"];
        }
    }
}

// --- FILTER FILM ---
$data_tampil = array_filter($semua_film, function ($film) use ($cari_film, $filter_genre) {
    $cocok_cari = true;
    if ($cari_film !== "") {
        $needle = mb_strtolower($cari_film);
        $cocok_cari = (
            mb_strpos(mb_strtolower($film["judul"]), $needle) !== false ||
            mb_strpos(mb_strtolower($film["genre"]), $needle) !== false
        );
    }

    $cocok_genre = true;
    if ($filter_genre !== "" && $filter_genre !== "semua") {
        $cocok_genre = (mb_strtolower($film["genre"]) === mb_strtolower($filter_genre));
    }

    return $cocok_cari && $cocok_genre;
});
$data_tampil = array_values($data_tampil);

// --- AMBIL DATA TRANSAKSI ---
$transaksi_list = [];
if ($role === "admin") {
    $sqlTrx = "SELECT t.id, t.kode_tiket, u.nama_lengkap, u.username, f.judul, t.jumlah_tiket, t.kursi, t.total_bayar, t.metode_bayar, t.created_at
               FROM transaksi_tiket t
               JOIN users u ON t.user_id = u.id
               JOIN film_tiket f ON t.film_id = f.id
               ORDER BY t.created_at DESC, t.id DESC";
    $resTrx = mysqli_query($conn, $sqlTrx);
    if ($resTrx) {
        while ($t = mysqli_fetch_assoc($resTrx)) {
            $transaksi_list[] = $t;
        }
    }
} elseif ($role === "user" && $userId > 0) {
    $sqlTrx = "SELECT t.id, t.kode_tiket, u.nama_lengkap, u.username, f.judul, t.jumlah_tiket, t.kursi, t.total_bayar, t.metode_bayar, t.created_at
               FROM transaksi_tiket t
               JOIN users u ON t.user_id = u.id
               JOIN film_tiket f ON t.film_id = f.id
               WHERE t.user_id = ?
               ORDER BY t.created_at DESC, t.id DESC";
    $stmtTrx = mysqli_prepare($conn, $sqlTrx);
    mysqli_stmt_bind_param($stmtTrx, "i", $userId);
    mysqli_stmt_execute($stmtTrx);
    $resTrx = mysqli_stmt_get_result($stmtTrx);
    while ($t = mysqli_fetch_assoc($resTrx)) {
        $transaksi_list[] = $t;
    }
}

function hitungPendapatan($harga, $penonton) {
    if ($harga < 0 || $penonton < 0) {
        throw new Exception("Nilai tidak boleh negatif.");
    }
    return $harga * $penonton;
}

function hitungStatistik($data) {
    $total_penonton   = 0;
    $total_pendapatan = 0;
    $max_penonton     = -INF;
    $min_penonton     = INF;
    $film_terlaris    = "-";
    $film_tersepi     = "-";
    $jumlah_data      = count($data);

    foreach ($data as $item) {
        $p = (int) $item["penonton"];
        $h = (int) $item["harga"];
        $total_penonton   += $p;
        $total_pendapatan += ($p * $h);

        if ($p > $max_penonton) {
            $max_penonton  = $p;
            $film_terlaris = $item["judul"];
        }
        if ($p < $min_penonton) {
            $min_penonton = $p;
            $film_tersepi = $item["judul"];
        }
    }

    return [
        "total_penonton"   => $total_penonton,
        "total_pendapatan" => $total_pendapatan,
        "rata_rata"        => $jumlah_data > 0 ? $total_penonton / $jumlah_data : 0,
        "max"              => $jumlah_data > 0 ? $max_penonton : 0,
        "min"              => $jumlah_data > 0 ? $min_penonton : 0,
        "terlaris"         => $film_terlaris,
        "tersepi"          => $film_tersepi
    ];
}

function klasifikasiPenonton($penonton) {
    if ($penonton > 1000) {
        return ["label" => "Blockbuster", "class" => "badge-gold"];
    } elseif ($penonton >= 700) {
        return ["label" => "Populer", "class" => "badge-red"];
    } else {
        return ["label" => "Standar", "class" => "badge-slate"];
    }
}

$statistik = hitungStatistik($semua_film);

$poster_tersedia = glob(__DIR__ . "/img/*.{svg,jpg,jpeg,png,webp}", GLOB_BRACE) ?: [];
$poster_names = array_map(fn($p) => "img/" . basename($p), $poster_tersedia);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bioskop Kota - Jadwal Tayang &amp; Tiket</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;500;700&family=Space+Grotesk:wght@600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="uts.css?v=3">
</head>
<body class="cinema-bg">
<div class="cinema-wrap">

    <!-- NAVBAR -->
    <header class="topbar">
        <div class="brand">
            <a href="index.php" class="brand-logo">BIOSKOP KOTA</a>
            <span class="brand-sub">Jadwal Tayang &amp; Loket Tiket</span>
        </div>

        <div class="nav-right">
            <?php if ($role === "user"): ?>
                <div class="coin-pill">
                    Saldo Demo: <strong>Rp <?php echo number_format($saldo_user, 0, ",", "."); ?></strong>
                </div>
            <?php endif; ?>

            <span class="role-chip role-<?php echo htmlspecialchars($role); ?>">
                <?php
                if ($role === "admin") echo "Penjual / Admin: " . htmlspecialchars($displayName);
                elseif ($role === "user") echo "Pembeli: " . htmlspecialchars($displayName);
                else echo "Pengunjung (Tanpa Login)";
                ?>
            </span>

            <div class="popup-btn-group">
                <?php if ($role === "guest"): ?>
                    <a href="register.php" class="btn btn-ghost btn-sm popup-btn">Daftar</a>
                    <a href="login.php" class="btn btn-crimson btn-sm popup-btn">Login</a>
                <?php else: ?>
                    <a href="logout.php" class="btn btn-danger btn-sm popup-btn">Keluar</a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <!-- HEADER JUDUL & RINGKASAN -->
    <section class="hero-banner">
        <div class="hero-copy">
            <span class="hero-tag">Jadwal Tayang Hari Ini</span>
            <h1>Pengolahan Data Tiket Bioskop</h1>
            <p>Raymunde Pedro Tsiompah (2510211006) • Bisnis Digital</p>
        </div>
        <div class="hero-metrics">
            <?php if ($role === "admin"): ?>
                <div class="metric-item">
                    <span>Pendapatan Tiket (Admin)</span>
                    <strong>Rp <?php echo number_format($statistik["total_pendapatan"], 0, ",", "."); ?></strong>
                </div>
            <?php endif; ?>
            <div class="metric-item">
                <span>Penonton Terbanyak</span>
                <strong><?php echo htmlspecialchars($statistik["terlaris"]); ?></strong>
            </div>
        </div>
    </section>

    <?php if ($pesan_notif): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($pesan_notif); ?></div>
    <?php endif; ?>
    <?php if ($pesan_error): ?>
        <div class="alert alert-error"><?php echo htmlspecialchars($pesan_error); ?></div>
    <?php endif; ?>

    <!-- KARTU TIKET UNTUK DITUNJUKKAN KE KASIR (SETELAH BELI) -->
    <?php if ($tiket_terbit): ?>
        <section class="cinema-card cashier-ticket-card" id="tiketKasirBox">
            <div class="ticket-header">
                <div>
                    <span class="ticket-tag">TIKET RESMI (TUNJUKKAN KE KASIR)</span>
                    <h2><?php echo htmlspecialchars($tiket_terbit["judul"]); ?></h2>
                </div>
                <div class="ticket-code-box">
                    <span>Kode Tiket</span>
                    <strong><?php echo htmlspecialchars($tiket_terbit["kode_tiket"]); ?></strong>
                </div>
            </div>
            <div class="ticket-details">
                <div><span>Pembeli:</span> <strong><?php echo htmlspecialchars($tiket_terbit["pembeli"]); ?></strong></div>
                <div><span>Kursi Terpilih:</span> <strong><?php echo htmlspecialchars($tiket_terbit["kursi"]); ?></strong></div>
                <div><span>Jumlah Tiket:</span> <strong><?php echo (int) $tiket_terbit["jumlah_tiket"]; ?> Kursi</strong></div>
                <div><span>Total Bayar Demo:</span> <strong>Rp <?php echo number_format($tiket_terbit["total_bayar"], 0, ",", "."); ?></strong></div>
            </div>
            <div class="ticket-actions">
                <button type="button" class="btn btn-gold btn-sm popup-btn" onclick="window.print()">Cetak / Tunjukkan ke Kasir</button>
            </div>
        </section>
    <?php endif; ?>

    <!-- DOMPET SALDO DEMO RUPIAH (USER) -->
    <?php if ($role === "user"): ?>
        <section class="cinema-card wallet-box">
            <div class="card-head">
                <div>
                    <h2>Saldo Demo Rupiah (Simulasi Pembayaran)</h2>
                    <p class="muted-text">Pembelian tiket memakai saldo demo rupiah (simulasi uang bohongan). Top up jika saldo kurang.</p>
                </div>
                <div class="saldo-besar">
                    Rp <?php echo number_format($saldo_user, 0, ",", "."); ?> <span>(Demo)</span>
                </div>
            </div>

            <form method="POST" class="topup-row">
                <input type="hidden" name="aksi" value="topup_koin">
                <select name="nominal_topup" required>
                    <option value="50000">+ Rp 50.000 (Demo)</option>
                    <option value="100000">+ Rp 100.000 (Demo)</option>
                    <option value="250000">+ Rp 250.000 (Demo)</option>
                </select>
                <button type="submit" class="btn btn-gold popup-btn">Top Up Rupiah</button>
            </form>
        </section>
    <?php endif; ?>

    <!-- FORM TAMBAH FILM (ADMIN / PENJUAL) -->
    <?php if ($role === "admin"): ?>
        <section class="cinema-card admin-box">
            <h2>Tambah Film Baru (Penjual / Admin)</h2>
            <form method="POST" class="admin-add-grid">
                <input type="hidden" name="aksi" value="tambah_film">
                <input type="text" name="judul" placeholder="Judul Film" required>
                <input type="text" name="genre" placeholder="Genre (Komedi, Horor, Drama...)" required>
                <select name="poster">
                    <?php foreach ($poster_names as $pName): ?>
                        <option value="<?php echo htmlspecialchars($pName); ?>"><?php echo htmlspecialchars($pName); ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="number" name="harga" placeholder="Harga Tiket (Rp)" min="0" required>
                <input type="number" name="penonton" placeholder="Penonton Awal" min="0" required>
                <button type="submit" class="btn btn-crimson popup-btn">Simpan Film</button>
            </form>
        </section>
    <?php endif; ?>

    <!-- PENCARIAN FILM & DAFTAR POSTER -->
    <section class="cinema-card">
        <div class="card-head">
            <h2>Cari &amp; Pilih Film</h2>
            <span class="muted-text">Menampilkan <?php echo count($data_tampil); ?> dari <?php echo count($semua_film); ?> film</span>
        </div>

        <form method="GET" class="search-bar" id="searchForm">
            <input
                type="text"
                id="searchInput"
                name="cari"
                value="<?php echo htmlspecialchars($cari_film); ?>"
                placeholder="Ketik judul film atau genre yang dicari..."
                autocomplete="off"
            >
            <select name="genre" id="genreSelect">
                <option value="semua">Semua Genre</option>
                <?php foreach ($genre_list as $g): ?>
                    <option value="<?php echo htmlspecialchars($g); ?>" <?php echo (mb_strtolower($filter_genre) === mb_strtolower($g)) ? "selected" : ""; ?>>
                        <?php echo htmlspecialchars($g); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-crimson popup-btn">Cari</button>
            <?php if ($cari_film !== "" || ($filter_genre !== "" && $filter_genre !== "semua")): ?>
                <a href="index.php" class="btn btn-ghost popup-btn">Reset</a>
            <?php endif; ?>
        </form>

        <div class="poster-grid" id="posterGrid">
            <?php if (empty($data_tampil)): ?>
                <p class="empty-search">Film yang kamu cari tidak ditemukan. Coba kata kunci atau genre lain.</p>
            <?php else: ?>
                <?php foreach ($data_tampil as $film):
                    $badge = klasifikasiPenonton((int) $film["penonton"]);
                    $bookedJson = htmlspecialchars(json_encode($film["booked_seats"]), ENT_QUOTES, "UTF-8");
                ?>
                    <article class="movie-card" data-title="<?php echo htmlspecialchars(mb_strtolower($film["judul"])); ?>" data-genre="<?php echo htmlspecialchars(mb_strtolower($film["genre"])); ?>">
                        <div class="poster-frame">
                            <img src="<?php echo htmlspecialchars($film["poster"]); ?>" alt="<?php echo htmlspecialchars($film["judul"]); ?>" loading="lazy">
                            <span class="poster-badge <?php echo $badge["class"]; ?>"><?php echo htmlspecialchars($badge["label"]); ?></span>
                        </div>
                        <div class="movie-body">
                            <span class="movie-genre"><?php echo htmlspecialchars($film["genre"]); ?></span>
                            <h3 class="movie-title"><?php echo htmlspecialchars($film["judul"]); ?></h3>
                            <div class="movie-meta">
                                <span>Rp <?php echo number_format($film["harga"], 0, ",", "."); ?></span>
                                <span><?php echo number_format($film["penonton"], 0, ",", "."); ?> Penonton</span>
                            </div>

                            <?php if ($role === "user"): ?>
                                <div class="popup-action-area" style="margin-top:8px;">
                                    <button
                                        type="button"
                                        class="btn btn-crimson btn-sm btn-full popup-btn open-seat-modal"
                                        data-film-id="<?php echo (int) $film["id"]; ?>"
                                        data-film-judul="<?php echo htmlspecialchars($film["judul"], ENT_QUOTES, "UTF-8"); ?>"
                                        data-film-harga="<?php echo (int) $film["harga"]; ?>"
                                        data-booked="<?php echo $bookedJson; ?>"
                                    >
                                        Pilih Kursi &amp; Beli
                                    </button>
                                </div>
                            <?php elseif ($role === "guest"): ?>
                                <div class="popup-action-area" style="margin-top:8px;">
                                    <a href="login.php" class="btn btn-ghost btn-sm btn-full popup-btn">Login untuk Beli</a>
                                </div>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>

    <!-- MODAL REKOMENDASI & PILIH KURSI STUDIO -->
    <?php if ($role === "user"): ?>
        <div class="seat-modal-backdrop" id="seatModalBackdrop" aria-hidden="true">
            <div class="seat-modal">
                <div class="seat-modal-head">
                    <div>
                        <span class="hero-tag">Pilih Kursi Studio</span>
                        <h2 id="modalFilmJudul">Judul Film</h2>
                        <p class="muted-text" id="modalFilmHargaText">Harga: Rp 0 / kursi</p>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm" id="closeSeatModal">Tutup</button>
                </div>

                <div class="seat-rec-bar">
                    <div>
                        <strong>Rekomendasi Kursi:</strong>
                        <span id="rekomendasiKursiText" class="rec-highlight">-</span>
                    </div>
                    <button type="button" class="btn btn-gold btn-xs popup-btn" id="pakaiRekomendasiBtn">Gunakan Rekomendasi</button>
                </div>

                <div class="screen-bar">LAYAR BIOSKOP</div>

                <div class="seat-grid" id="seatGrid"></div>

                <div class="seat-legend">
                    <span><i class="leg-box leg-avail"></i> Kosong</span>
                    <span><i class="leg-box leg-rec"></i> Rekomendasi</span>
                    <span><i class="leg-box leg-selected"></i> Dipilih Kamu</span>
                    <span><i class="leg-box leg-booked"></i> Terisi</span>
                </div>

                <form method="POST" id="seatCheckoutForm" class="seat-checkout-box">
                    <input type="hidden" name="aksi" value="beli_tiket">
                    <input type="hidden" name="film_id" id="modalFilmId" value="">
                    <input type="hidden" name="kursi_terpilih" id="modalKursiInput" value="">

                    <div class="checkout-summary">
                        <span>Kursi dipilih: <strong id="selectedSeatsLabel">Belum ada</strong></span>
                        <span>Total Bayar Demo: <strong id="totalBayarLabel">Rp 0</strong></span>
                    </div>

                    <button type="submit" class="btn btn-crimson btn-full popup-btn" id="submitSeatBtn">Bayar &amp; Terbitkan Tiket Kasir</button>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- STATISTIK -->
    <section class="cinema-card">
        <h2>Rekap Statistik</h2>
        <div class="stats-grid">
            <div class="stat-tile">
                <span>Jumlah Film</span>
                <strong><?php echo count($semua_film); ?></strong>
            </div>
            <div class="stat-tile">
                <span>Total Penonton</span>
                <strong><?php echo number_format($statistik["total_penonton"], 0, ",", "."); ?></strong>
            </div>
            <div class="stat-tile">
                <span>Rata-rata Penonton</span>
                <strong><?php echo number_format($statistik["rata_rata"], 1, ",", "."); ?></strong>
            </div>
            <div class="stat-tile accent-tile">
                <span>Penonton Tertinggi</span>
                <strong><?php echo number_format($statistik["max"], 0, ",", "."); ?></strong>
                <small><?php echo htmlspecialchars($statistik["terlaris"]); ?></small>
            </div>
        </div>
    </section>

    <!-- TABEL REKAP DATA -->
    <section class="cinema-card">
        <h2>Tabel Data <?php echo ($role === "admin") ? "&amp; Pendapatan Tiket" : "Tayang"; ?></h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>No</th>
                        <th>Film</th>
                        <th>Genre</th>
                        <th>Harga</th>
                        <th>Penonton</th>
                        <?php if ($role === "admin"): ?>
                            <th>Pendapatan</th>
                        <?php endif; ?>
                        <th>Status</th>
                        <?php if ($role === "admin"): ?>
                            <th>Aksi Penjual</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($data_tampil as $i => $row):
                        try {
                            $pendapatan = hitungPendapatan($row["harga"], $row["penonton"]);
                        } catch (Exception $e) {
                            $pendapatan = 0;
                        }
                        $badge = klasifikasiPenonton((int) $row["penonton"]);
                    ?>
                        <tr>
                            <td><?php echo $i + 1; ?></td>
                            <td><strong><?php echo htmlspecialchars($row["judul"]); ?></strong></td>
                            <td><?php echo htmlspecialchars($row["genre"]); ?></td>
                            <td>Rp <?php echo number_format($row["harga"], 0, ",", "."); ?></td>
                            <td><?php echo number_format($row["penonton"], 0, ",", "."); ?></td>
                            <?php if ($role === "admin"): ?>
                                <td><strong>Rp <?php echo number_format($pendapatan, 0, ",", "."); ?></strong></td>
                            <?php endif; ?>
                            <td><span class="poster-badge static-badge <?php echo $badge["class"]; ?>"><?php echo htmlspecialchars($badge["label"]); ?></span></td>

                            <?php if ($role === "admin"): ?>
                                <td>
                                    <div class="admin-actions">
                                        <form method="POST" class="inline-row">
                                            <input type="hidden" name="aksi" value="update_film">
                                            <input type="hidden" name="id" value="<?php echo (int) $row["id"]; ?>">
                                            <input type="number" name="harga" value="<?php echo (int) $row["harga"]; ?>" min="0" class="mini-num" title="Harga">
                                            <input type="number" name="penonton" value="<?php echo (int) $row["penonton"]; ?>" min="0" class="mini-num" title="Penonton">
                                            <button type="submit" class="btn btn-gold btn-xs popup-btn">Simpan</button>
                                        </form>
                                        <form method="POST" class="inline-row" onsubmit="return confirm('Hapus film ini?');">
                                            <input type="hidden" name="aksi" value="hapus_film">
                                            <input type="hidden" name="id" value="<?php echo (int) $row["id"]; ?>">
                                            <button type="submit" class="btn btn-danger btn-xs popup-btn">Hapus</button>
                                        </form>
                                    </div>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- RIWAYAT & TIKET KASIR -->
    <?php if ($role === "admin" || $role === "user"): ?>
        <section class="cinema-card">
            <div class="card-head">
                <h2>
                    <?php echo ($role === "admin") ? "Daftar Pembelian Tiket (Laporan Penjual / Admin)" : "Tiket Saya (Tunjukkan Kode ke Kasir)"; ?>
                </h2>
                <span class="muted-text">Pembayaran Simulasi Rupiah Demo</span>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>No</th>
                            <th>Kode Tiket</th>
                            <?php if ($role === "admin"): ?>
                                <th>Pembeli</th>
                            <?php endif; ?>
                            <th>Film</th>
                            <th>Kursi</th>
                            <th>Jumlah</th>
                            <?php if ($role === "admin"): ?>
                                <th>Total Bayar</th>
                            <?php endif; ?>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($transaksi_list)): ?>
                            <tr>
                                <td colspan="<?php echo ($role === "admin") ? 8 : 6; ?>" class="center-muted">
                                    Belum ada pembelian tiket.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($transaksi_list as $idx => $trx): ?>
                                <tr>
                                    <td><?php echo $idx + 1; ?></td>
                                    <td><strong><?php echo htmlspecialchars($trx["kode_tiket"] ?: ("TIX-" . $trx["id"])); ?></strong></td>
                                    <?php if ($role === "admin"): ?>
                                        <td>
                                            <strong><?php echo htmlspecialchars($trx["nama_lengkap"]); ?></strong>
                                            <small class="block-muted">@<?php echo htmlspecialchars($trx["username"]); ?></small>
                                        </td>
                                    <?php endif; ?>
                                    <td><strong><?php echo htmlspecialchars($trx["judul"]); ?></strong></td>
                                    <td><span class="seat-pill"><?php echo htmlspecialchars($trx["kursi"] ?: "-"); ?></span></td>
                                    <td><?php echo (int) $trx["jumlah_tiket"]; ?> kursi</td>
                                    <?php if ($role === "admin"): ?>
                                        <td><strong>Rp <?php echo number_format($trx["total_bayar"], 0, ",", "."); ?></strong></td>
                                    <?php endif; ?>
                                    <td><span class="poster-badge static-badge badge-gold">Siap Kasir</span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <!-- KESIMPULAN -->
    <section class="cinema-card note-box">
        <h2>Catatan Analisis</h2>
        <p>
            Film <strong><?php echo htmlspecialchars($statistik["terlaris"]); ?></strong> mencatat jumlah penonton tertinggi (<strong><?php echo number_format($statistik["max"], 0, ",", "."); ?> orang</strong>), sedangkan penonton terendah berada pada <strong><?php echo htmlspecialchars($statistik["tersepi"]); ?></strong> (<strong><?php echo number_format($statistik["min"], 0, ",", "."); ?> orang</strong>). Pengaturan jadwal tayang sebaiknya memprioritaskan film berstatus <em>Blockbuster</em>.
        </p>
    </section>

    <footer class="cinema-footer">
        <p>&copy; 2026 Bioskop Kota • Raymunde Pedro Tsiompah (2510211006) • Saldo Demo adalah simulasi uang bohongan (Rupiah).</p>
    </footer>
</div>

<script>
// Filter pencarian instan
const searchInput = document.getElementById("searchInput");
const genreSelect = document.getElementById("genreSelect");
const cards = document.querySelectorAll("#posterGrid .movie-card");

function filterInstan() {
    if (!searchInput || !genreSelect || cards.length === 0) return;
    const q = searchInput.value.trim().toLowerCase();
    const g = genreSelect.value.trim().toLowerCase();

    cards.forEach((card) => {
        const title = card.dataset.title || "";
        const genre = card.dataset.genre || "";
        const matchText = q === "" || title.includes(q) || genre.includes(q);
        const matchGenre = g === "" || g === "semua" || genre === g;
        card.style.display = (matchText && matchGenre) ? "" : "none";
    });
}

if (searchInput) searchInput.addEventListener("input", filterInstan);
if (genreSelect) genreSelect.addEventListener("change", filterInstan);

// Modal Rekomendasi & Pilih Kursi Studio
const modalBackdrop = document.getElementById("seatModalBackdrop");
const closeSeatModal = document.getElementById("closeSeatModal");
const seatGrid = document.getElementById("seatGrid");
const modalFilmJudul = document.getElementById("modalFilmJudul");
const modalFilmHargaText = document.getElementById("modalFilmHargaText");
const modalFilmId = document.getElementById("modalFilmId");
const modalKursiInput = document.getElementById("modalKursiInput");
const selectedSeatsLabel = document.getElementById("selectedSeatsLabel");
const totalBayarLabel = document.getElementById("totalBayarLabel");
const rekomendasiKursiText = document.getElementById("rekomendasiKursiText");
const pakaiRekomendasiBtn = document.getElementById("pakaiRekomendasiBtn");
const seatCheckoutForm = document.getElementById("seatCheckoutForm");

const rows = ["A", "B", "C", "D", "E"];
const cols = [1, 2, 3, 4, 5, 6, 7, 8];
// Urutan prioritas rekomendasi kursi tengah & nyaman
const preferredOrder = [
    "C4", "C5", "C3", "C6",
    "D4", "D5", "D3", "D6",
    "B4", "B5", "B3", "B6",
    "C2", "C7", "D2", "D7",
    "A4", "A5", "E4", "E5"
];

let currentBooked = [];
let currentRecommended = [];
let currentSelected = [];
let currentHarga = 0;

function formatRp(num) {
    return "Rp " + Number(num || 0).toLocaleString("id-ID");
}

function updateSummary() {
    selectedSeatsLabel.textContent = currentSelected.length > 0 ? currentSelected.join(", ") : "Belum ada";
    modalKursiInput.value = currentSelected.join(",");
    totalBayarLabel.textContent = formatRp(currentSelected.length * currentHarga);
}

function renderSeats() {
    seatGrid.innerHTML = "";
    rows.forEach((r) => {
        cols.forEach((c) => {
            const code = r + c;
            const btn = document.createElement("button");
            btn.type = "button";
            btn.className = "seat-btn";
            btn.textContent = code;

            const isBooked = currentBooked.includes(code);
            const isRec = currentRecommended.includes(code);
            const isSel = currentSelected.includes(code);

            if (isBooked) {
                btn.classList.add("seat-booked");
                btn.disabled = true;
            } else {
                if (isRec) btn.classList.add("seat-rec");
                if (isSel) btn.classList.add("seat-selected");

                btn.addEventListener("click", () => {
                    if (currentSelected.includes(code)) {
                        currentSelected = currentSelected.filter((item) => item !== code);
                    } else {
                        currentSelected.push(code);
                    }
                    renderSeats();
                    updateSummary();
                });
            }

            seatGrid.appendChild(btn);
        });
    });
}

document.querySelectorAll(".open-seat-modal").forEach((btn) => {
    btn.addEventListener("click", () => {
        const filmId = btn.dataset.filmId;
        const judul = btn.dataset.filmJudul;
        currentHarga = Number(btn.dataset.filmHarga || 0);
        currentBooked = JSON.parse(btn.dataset.booked || "[]");

        const freeSeats = preferredOrder.filter((code) => !currentBooked.includes(code));
        currentRecommended = freeSeats.slice(0, 2);
        currentSelected = [...currentRecommended];

        modalFilmId.value = filmId;
        modalFilmJudul.textContent = judul;
        modalFilmHargaText.textContent = "Harga: " + formatRp(currentHarga) + " / kursi";
        rekomendasiKursiText.textContent = currentRecommended.length > 0 ? currentRecommended.join(", ") : "Penuh";

        renderSeats();
        updateSummary();

        modalBackdrop.classList.add("show");
        modalBackdrop.setAttribute("aria-hidden", "false");
    });
});

if (pakaiRekomendasiBtn) {
    pakaiRekomendasiBtn.addEventListener("click", () => {
        currentSelected = [...currentRecommended];
        renderSeats();
        updateSummary();
    });
}

if (closeSeatModal && modalBackdrop) {
    closeSeatModal.addEventListener("click", () => {
        modalBackdrop.classList.remove("show");
        modalBackdrop.setAttribute("aria-hidden", "true");
    });
    modalBackdrop.addEventListener("click", (e) => {
        if (e.target === modalBackdrop) {
            modalBackdrop.classList.remove("show");
            modalBackdrop.setAttribute("aria-hidden", "true");
        }
    });
}

if (seatCheckoutForm) {
    seatCheckoutForm.addEventListener("submit", (e) => {
        if (currentSelected.length < 1) {
            e.preventDefault();
            alert("Pilih minimal 1 kursi terlebih dahulu.");
        }
    });
}
</script>
</body>
</html>