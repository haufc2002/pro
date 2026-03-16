<?php
declare(strict_types=1);

session_start();

const DB_PATH = __DIR__ . '/data/app.sqlite';
const UPLOAD_DIR = __DIR__ . '/uploads';

if (!is_dir(__DIR__ . '/data')) {
    mkdir(__DIR__ . '/data', 0777, true);
}
if (!is_dir(UPLOAD_DIR)) {
    mkdir(UPLOAD_DIR, 0777, true);
}

$pdo = new PDO('sqlite:' . DB_PATH);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));

$action = $_GET['action'] ?? 'dashboard';
$errors = [];
$success = null;

function currentUser(): ?array
{
    return $_SESSION['user'] ?? null;
}

function requireAuth(): void
{
    if (!currentUser()) {
        header('Location: ?action=login');
        exit;
    }
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

if ($action === 'register' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName = trim($_POST['full_name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    if ($fullName === '') {
        $errors[] = 'Vui lòng nhập họ tên.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Email không hợp lệ.';
    }
    if (strlen($password) < 6) {
        $errors[] = 'Mật khẩu cần tối thiểu 6 ký tự.';
    }

    if (!$errors) {
        try {
            $stmt = $pdo->prepare('INSERT INTO users (full_name, email, password_hash, created_at) VALUES (?, ?, ?, ?)');
            $stmt->execute([
                $fullName,
                $email,
                password_hash($password, PASSWORD_DEFAULT),
                date('c')
            ]);
            $success = 'Đăng ký thành công. Mời bạn đăng nhập.';
            $action = 'login';
        } catch (PDOException $exception) {
            $errors[] = 'Email đã tồn tại.';
        }
    }
}

if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user && password_verify($password, $user['password_hash'])) {
        $_SESSION['user'] = [
            'id' => (int) $user['id'],
            'full_name' => $user['full_name'],
            'email' => $user['email']
        ];
        header('Location: ?action=dashboard');
        exit;
    }

    $errors[] = 'Sai email hoặc mật khẩu.';
}

if ($action === 'logout') {
    session_destroy();
    header('Location: ?action=login');
    exit;
}

if ($action === 'create_loan' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAuth();
    $borrowerName = trim($_POST['borrower_name'] ?? '');
    $lenderName = trim($_POST['lender_name'] ?? '');
    $amount = (float) ($_POST['amount'] ?? 0);
    $loanDate = $_POST['loan_date'] ?? '';
    $note = trim($_POST['note'] ?? '');
    $imagePath = null;

    if ($borrowerName === '') {
        $errors[] = 'Vui lòng nhập tên người vay.';
    }
    if ($lenderName === '') {
        $errors[] = 'Vui lòng nhập tên người cho vay.';
    }
    if ($amount <= 0) {
        $errors[] = 'Số tiền phải lớn hơn 0.';
    }
    if ($loanDate === '') {
        $errors[] = 'Vui lòng chọn ngày vay.';
    }

    if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
        $tmp = $_FILES['photo']['tmp_name'];
        $mime = mime_content_type($tmp);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $errors[] = 'Ảnh phải là JPG, PNG hoặc WEBP.';
        } else {
            $extension = pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION) ?: 'jpg';
            $filename = uniqid('loan_', true) . '.' . strtolower($extension);
            $target = UPLOAD_DIR . '/' . $filename;
            if (!move_uploaded_file($tmp, $target)) {
                $errors[] = 'Tải ảnh lên thất bại.';
            } else {
                $imagePath = 'uploads/' . $filename;
            }
        }
    }

    if (!$errors) {
        $stmt = $pdo->prepare('INSERT INTO loans (user_id, borrower_name, lender_name, amount, loan_date, image_path, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            currentUser()['id'],
            $borrowerName,
            $lenderName,
            $amount,
            $loanDate,
            $imagePath,
            $note,
            date('c')
        ]);
        header('Location: ?action=dashboard&created=1');
        exit;
    }
}

$loanRows = [];
$statsByLender = [];
$statsByBorrower = [];
$totalAmount = 0;

if (currentUser()) {
    $stmt = $pdo->prepare('SELECT * FROM loans WHERE user_id = ? ORDER BY loan_date DESC, id DESC');
    $stmt->execute([currentUser()['id']]);
    $loanRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($loanRows as $loan) {
        $totalAmount += (float) $loan['amount'];

        $lender = $loan['lender_name'];
        $borrower = $loan['borrower_name'];

        $statsByLender[$lender] = ($statsByLender[$lender] ?? 0) + (float) $loan['amount'];
        $statsByBorrower[$borrower] = ($statsByBorrower[$borrower] ?? 0) + (float) $loan['amount'];
    }

    arsort($statsByLender);
    arsort($statsByBorrower);
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quản lý vay nợ thông minh</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        :root { color-scheme: light dark; }
        body {
            font-family: Inter, system-ui, sans-serif;
            margin: 0;
            background: #f4f6fb;
            color: #1f2937;
        }
        .container { max-width: 1100px; margin: 30px auto; padding: 0 16px; }
        .card {
            background: white;
            border-radius: 14px;
            box-shadow: 0 8px 28px rgba(15, 23, 42, 0.08);
            padding: 20px;
            margin-bottom: 20px;
        }
        h1, h2, h3 { margin-top: 0; }
        .grid { display: grid; gap: 16px; }
        .grid-2 { grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); }
        label { display: block; font-weight: 600; margin-bottom: 6px; }
        input, textarea, button {
            width: 100%;
            padding: 10px 12px;
            border-radius: 10px;
            border: 1px solid #cbd5e1;
            font-size: 14px;
            box-sizing: border-box;
        }
        button {
            background: #2563eb;
            color: white;
            border: none;
            font-weight: 700;
            cursor: pointer;
        }
        button:hover { background: #1d4ed8; }
        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }
        .alert { padding: 10px 14px; border-radius: 10px; margin-bottom: 14px; }
        .alert.error { background: #fee2e2; color: #991b1b; }
        .alert.success { background: #dcfce7; color: #166534; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; padding: 10px; border-bottom: 1px solid #e2e8f0; }
        .badge { background: #dbeafe; color: #1e40af; padding: 6px 10px; border-radius: 999px; font-size: 12px; }
        .loan-image { width: 60px; height: 60px; object-fit: cover; border-radius: 8px; }
        .empty { color: #64748b; font-style: italic; }
        a.button-link {
            text-decoration: none;
            display: inline-block;
            padding: 8px 12px;
            background: #334155;
            color: #fff;
            border-radius: 8px;
        }
    </style>
</head>
<body>
<div class="container">
    <?php if ($action === 'login' || $action === 'register'): ?>
        <div class="card" style="max-width: 430px; margin: 80px auto;">
            <h1><?= $action === 'login' ? 'Đăng nhập' : 'Đăng ký tài khoản' ?></h1>
            <p>Đồng bộ dữ liệu vay nợ giữa các thiết bị qua tài khoản đăng nhập.</p>

            <?php foreach ($errors as $error): ?>
                <div class="alert error"><?= h($error) ?></div>
            <?php endforeach; ?>
            <?php if ($success): ?>
                <div class="alert success"><?= h($success) ?></div>
            <?php endif; ?>

            <form method="post" action="?action=<?= $action ?>">
                <?php if ($action === 'register'): ?>
                    <label for="full_name">Họ tên</label>
                    <input id="full_name" name="full_name" required>
                <?php endif; ?>

                <label for="email">Email</label>
                <input type="email" id="email" name="email" required>

                <label for="password">Mật khẩu</label>
                <input type="password" id="password" name="password" required>

                <button type="submit" style="margin-top: 12px;"><?= $action === 'login' ? 'Đăng nhập' : 'Tạo tài khoản' ?></button>
            </form>

            <p style="margin-top:14px;">
                <?php if ($action === 'login'): ?>
                    Chưa có tài khoản? <a href="?action=register">Đăng ký ngay</a>
                <?php else: ?>
                    Đã có tài khoản? <a href="?action=login">Đăng nhập</a>
                <?php endif; ?>
            </p>
        </div>
    <?php else: ?>
        <?php requireAuth(); ?>
        <div class="topbar">
            <div>
                <h1>Dashboard quản lý vay nợ</h1>
                <span class="badge">Xin chào <?= h(currentUser()['full_name']) ?></span>
            </div>
            <a class="button-link" href="?action=logout">Đăng xuất</a>
        </div>

        <?php if (isset($_GET['created'])): ?>
            <div class="alert success">Đã thêm khoản vay thành công.</div>
        <?php endif; ?>
        <?php foreach ($errors as $error): ?>
            <div class="alert error"><?= h($error) ?></div>
        <?php endforeach; ?>

        <div class="grid grid-2">
            <div class="card">
                <h2>Ghi khoản vay</h2>
                <form method="post" action="?action=create_loan" enctype="multipart/form-data" class="grid">
                    <div>
                        <label for="borrower_name">Người vay</label>
                        <input id="borrower_name" name="borrower_name" required>
                    </div>
                    <div>
                        <label for="lender_name">Người cho vay</label>
                        <input id="lender_name" name="lender_name" required>
                    </div>
                    <div>
                        <label for="amount">Số tiền</label>
                        <input id="amount" type="number" step="0.01" name="amount" required>
                    </div>
                    <div>
                        <label for="loan_date">Ngày vay</label>
                        <input id="loan_date" type="date" name="loan_date" required>
                    </div>
                    <div>
                        <label for="photo">Ảnh chứng từ</label>
                        <input id="photo" type="file" name="photo" accept="image/*">
                    </div>
                    <div>
                        <label for="note">Ghi chú</label>
                        <textarea id="note" name="note" rows="3" placeholder="Nội dung khoản vay..."></textarea>
                    </div>
                    <button type="submit">Lưu khoản vay</button>
                </form>
            </div>

            <div class="card">
                <h2>Thống kê thông minh</h2>
                <p><strong>Tổng dư nợ theo tài khoản:</strong> <?= number_format($totalAmount, 0, ',', '.') ?> đ</p>
                <canvas id="lenderChart" height="160"></canvas>
                <canvas id="borrowerChart" height="160" style="margin-top:20px;"></canvas>
            </div>
        </div>

        <div class="card">
            <h2>Danh sách khoản vay</h2>
            <?php if (!$loanRows): ?>
                <p class="empty">Chưa có khoản vay nào.</p>
            <?php else: ?>
                <table>
                    <thead>
                    <tr>
                        <th>Ngày vay</th>
                        <th>Người vay</th>
                        <th>Người cho vay</th>
                        <th>Số tiền</th>
                        <th>Ảnh</th>
                        <th>Ghi chú</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($loanRows as $loan): ?>
                        <tr>
                            <td><?= h($loan['loan_date']) ?></td>
                            <td><?= h($loan['borrower_name']) ?></td>
                            <td><?= h($loan['lender_name']) ?></td>
                            <td><?= number_format((float) $loan['amount'], 0, ',', '.') ?> đ</td>
                            <td>
                                <?php if ($loan['image_path']): ?>
                                    <img class="loan-image" src="<?= h($loan['image_path']) ?>" alt="Ảnh khoản vay">
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>
                            <td><?= h($loan['note'] ?: '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <script>
            const lenderData = <?= json_encode(['labels' => array_keys($statsByLender), 'data' => array_values($statsByLender)], JSON_UNESCAPED_UNICODE) ?>;
            const borrowerData = <?= json_encode(['labels' => array_keys($statsByBorrower), 'data' => array_values($statsByBorrower)], JSON_UNESCAPED_UNICODE) ?>;

            function createChart(canvasId, dataset, title, color) {
                const el = document.getElementById(canvasId);
                if (!el || dataset.labels.length === 0) {
                    return;
                }
                new Chart(el, {
                    type: 'bar',
                    data: {
                        labels: dataset.labels,
                        datasets: [{
                            label: 'Số tiền (đ)',
                            data: dataset.data,
                            backgroundColor: color
                        }]
                    },
                    options: {
                        responsive: true,
                        plugins: {
                            legend: { display: false },
                            title: { display: true, text: title }
                        },
                        scales: {
                            y: {
                                beginAtZero: true
                            }
                        }
                    }
                });
            }

            createChart('lenderChart', lenderData, 'Phân tích theo người cho vay', '#2563eb');
            createChart('borrowerChart', borrowerData, 'Phân tích theo người vay', '#059669');
        </script>
    <?php endif; ?>
</div>
</body>
</html>
