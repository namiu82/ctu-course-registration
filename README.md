# Hệ thống Quản lý Kế hoạch Học tập & Đăng ký Học phần (DKHP CTU)

Ứng dụng web xây dựng bằng **PHP & MySQL** mô phỏng quy trình quản lý đào tạo tín chỉ tại **Trường Công nghệ Thông tin và Truyền thông – Đại học Cần Thơ (CICT – CTU)**, từ khâu lập Kế hoạch Học tập (KHHT), duyệt mở lớp học phần theo nhu cầu, đăng ký học phần, đến nhập điểm và cố vấn học tập.

---

## 1. Giới thiệu dự án & Bài toán giải quyết

Trong đào tạo theo học chế tín chỉ, quy trình học vụ đòi hỏi sự phối hợp chặt chẽ giữa **Phòng Đào tạo**, **Giảng viên / Cố vấn học tập** và **Sinh viên**. Dự án được xây dựng nhằm giải quyết các bài toán thực tế:

- **Xác thực 1 cổng & phân quyền đa vai trò (RBAC):** Một tài khoản cán bộ có thể đồng thời đảm nhận nhiều vai trò (ví dụ: vừa là Giảng viên, vừa là Cố vấn học tập hoặc Quản trị Đào tạo) và chuyển đổi linh hoạt giữa các phân hệ.
- **Lập Kế hoạch Học tập (KHHT) gắn với Chương trình Đào tạo:** Hỗ trợ 8 ngành hệ Kỹ sư (161 tín chỉ/ngành), theo dõi tiến độ tích lũy và làm cơ sở tổng hợp nhu cầu mở lớp.
- **Mở lớp học phần theo nhu cầu thực tế & kiểm tra xung đột lịch:** Quản trị viên xem thống kê nhu cầu KHHT của sinh viên, tạo lớp học phần, xếp phòng/giảng viên có kiểm tra trùng lịch tự động.
- **Đăng ký học phần theo đợt học vụ động:** Kiểm tra tự động thời gian mở đợt (`DOT_HOC_VU`), giới hạn tín chỉ tối đa (kể cả ngưỡng sinh viên cảnh báo học vụ), điều kiện tiên quyết/song hành, sĩ số lớp và trùng thời khóa biểu.
- **Theo dõi kết quả học tập, học phí và cảnh báo học vụ:** Tự động quy đổi điểm hệ 10 sang điểm chữ & hệ 4 chuẩn CTU, tính GPA/CPA, in bảng điểm (kèm mã QR) và hỗ trợ cố vấn học tập ghi nhận tư vấn học vụ.

---

## 2. Công nghệ sử dụng

- **Backend:** PHP 8.x (PDO, `password_hash` / `password_verify` chuẩn BCrypt, Session, GD Captcha)
- **Cơ sở dữ liệu:** MySQL / MariaDB (Engine `InnoDB`, charset `utf8mb4_unicode_ci`, chuẩn hóa quan hệ & khóa ngoại)
- **Frontend:** HTML5, CSS3 (`assets/css/app.css`), JavaScript (Vanilla JS), Bootstrap 5.3.2, Font Awesome 6.5.1
- **Môi trường phát triển:** XAMPP (Apache + MariaDB + PHP)

---

## 3. Các vai trò và tính năng chính

Hệ thống hỗ trợ đăng nhập chung tại `login.php` (có mã xác nhận Captcha) và phân luồng theo 4 vai trò trong cơ sở dữ liệu:

### Sinh viên (`SINH_VIEN`)
- Xem thông tin cá nhân, tiến độ tích lũy tín chỉ, GPA/CPA và thông báo học vụ.
- Lập và điều chỉnh **Kế hoạch Học tập (KHHT)** theo học kỳ dựa trên CTĐT chuẩn của ngành.
- **Đăng ký / rút học phần** trực tuyến theo đợt, tự động kiểm tra tiên quyết, giới hạn tín chỉ và trùng lịch học.
- Tra cứu **Kết quả học tập**, lịch sử điểm từng học kỳ và **in bảng điểm** có mã QR xác thực.
- Đổi mật khẩu tài khoản trực tiếp trên giao diện.

### Giảng viên (`GIANG_VIEN`) & Cố vấn học tập (`CO_VAN_HOC_TAP`)
- Xem tổng quan phân công giảng dạy và lịch dạy theo học kỳ.
- Quản lý danh sách lớp học phần phụ trách, **in danh sách lớp**.
- **Nhập điểm** quá trình, điểm cuối kỳ và chốt điểm lớp học phần trong đợt nhập điểm.
- Theo dõi lớp chuyên ngành được phân công **Cố vấn học tập**, xem sinh viên có nguy cơ cảnh báo học vụ, lịch sinh hoạt CVHT và lưu nhật ký tư vấn học vụ.

### Quản trị Đào tạo (`QUAN_TRI_DAO_TAO`)
- Dashboard tổng quan số liệu sinh viên, cán bộ, lớp học phần và đợt học vụ.
- **Mở lớp từ nhu cầu KHHT:** Thống kê số lượng sinh viên đăng ký KHHT theo từng học phần, tạo lớp học phần và kiểm tra trùng phòng/lịch giảng dạy qua API nội bộ (`quan_tri/api_check_lich.php`).
- **Quản lý đợt học vụ & quy định đăng ký:** Cấu hình thời gian mở/đóng các đợt (`LAP_KHHT`, `DANG_KY_HOC_PHAN`, `RUT_HOC_PHAN`, `NHAP_DIEM`), giới hạn tín chỉ, quy định kiểm tra tiên quyết/trùng lịch.
- **Quản lý danh mục đào tạo:** Đơn vị, ngành đào tạo, học phần, phòng học.
- **Quản lý người dùng & phân quyền:** Thêm/sửa sinh viên, cán bộ, phân quyền RBAC và cấp lại mật khẩu tạm thời.
- **Quản lý học phí:** Cấu hình đơn giá tín chỉ theo khối ngành/khối kiến thức và cập nhật tình trạng thanh toán học phí.

---

## 4. Cấu trúc thư mục

```text
dkhp_ctu/
├── assets/
│   └── css/
│       └── app.css                  # Stylesheet giao diện chung
├── config/
│   ├── database.example.php         # File mẫu cấu hình kết nối PDO chính
│   └── db.example.php               # File mẫu cấu hình kết nối phụ (legacy)
├── database/
│   ├── schema.sql                   # Cấu trúc toàn bộ bảng, chỉ mục & khóa ngoại
│   └── seed.php                     # Script sinh dữ liệu mẫu (khoa, ngành, GV, SV, điểm, KHHT)
├── docs/
│   └── khht_mau_k52/                # Tài liệu KHHT mẫu K52 & dữ liệu JSON dùng cho seed.php
├── giang_vien/                      # Phân hệ Giảng viên & Cố vấn học tập
│   ├── index.php                    # Tổng quan & lịch dạy
│   ├── lop_day.php                  # Danh sách lớp giảng dạy
│   ├── nhap_diem.php                # Nhập & chốt điểm học phần
│   ├── in_danh_sach_lop.php         # Xuất/in danh sách sinh viên lớp học phần
│   └── co_van.php                   # Quản lý lớp cố vấn học tập
├── includes/                        # Thành phần dùng chung (auth, layout, helper)
│   ├── academic_helpers.php         # Logic học kỳ động, quy đổi điểm, tính GPA/CPA
│   ├── auth.php                     # Xác thực, phân quyền RBAC, điều hướng cổng
│   ├── layout.php                   # Khung giao diện chung cho cả 3 phân hệ
│   ├── qr_svg.php                   # Tạo mã QR dạng SVG cho bảng điểm
│   ├── header.php                   # Header dùng chung (legacy)
│   └── footer.php                   # Footer dùng chung
├── quan_tri/                        # Phân hệ Quản trị Đào tạo
│   ├── index.php                    # Tổng quan quản trị
│   ├── mo_lop.php                   # Thống kê nhu cầu KHHT & duyệt mở lớp
│   ├── api_check_lich.php           # API kiểm tra trùng phòng/lịch giảng dạy
│   ├── lich_helpers.php             # Hàm hỗ trợ xử lý lịch học
│   ├── dot_hoc_vu.php               # Quản lý đợt học vụ & quy định đăng ký
│   ├── dao_tao.php                  # Quản lý danh mục đào tạo
│   ├── nguoi_dung.php               # Quản lý tài khoản & phân quyền
│   └── hoc_phi.php                  # Cấu hình & theo dõi học phí
├── sinh_vien/                       # Phân hệ Sinh viên
│   ├── index.php                    # Thông tin cá nhân & tổng quan học tập
│   ├── khht.php                     # Lập Kế hoạch Học tập
│   ├── dang_ky.php                  # Đăng ký / rút học phần
│   ├── ket_qua.php                  # Xem kết quả học tập
│   └── in_bang_diem.php             # In bảng điểm cá nhân
├── captcha.php                      # Sinh ảnh Captcha đăng nhập
├── doi_mat_khau.php                 # Xử lý đổi mật khẩu
├── index.php                        # Điểm vào ứng dụng, điều hướng theo vai trò
├── login.php                        # Trang đăng nhập 1 cổng
├── logout.php                       # Đăng xuất phiên làm việc
├── .gitignore                       # Chặn file cấu hình thật, file rác IDE/OS
└── README.md                        # Tài liệu hướng dẫn dự án
```

---

## 5. Hướng dẫn cài đặt và chạy trên XAMPP

### Yêu cầu môi trường
- **XAMPP** (khuyến nghị PHP `8.1+` và MariaDB/MySQL `10.4+`).
- Bật extension `pdo_mysql` và `gd` (cho Captcha) trong `php.ini` (mặc định XAMPP đã hỗ trợ).

### Bước 1: Tải mã nguồn vào thư mục web root của XAMPP
Clone hoặc giải nén dự án vào thư mục `htdocs`:

```bash
cd C:\xampp\htdocs
git clone <URL_REPOSITORY_CUA_BAN> dkhp_ctu
```

### Bước 2: Tạo file cấu hình từ file `.example`
Trong thư mục `config/`, sao chép và đổi tên 2 file mẫu sau:

1. `config/database.example.php` → **`config/database.php`**
2. `config/db.example.php` → **`config/db.php`**

Mở cả 2 file vừa tạo và cập nhật thông tin kết nối MySQL (với cấu hình XAMPP mặc định):

```php
// Trong config/database.php
$host     = getenv('DKHP_DB_HOST') ?: '127.0.0.1';
$port     = getenv('DKHP_DB_PORT') ?: '3306';
$dbname   = getenv('DKHP_DB_NAME') ?: 'dkhp_ctu';
$username = getenv('DKHP_DB_USER') ?: 'root';
$password = getenv('DKHP_DB_PASS') !== false ? (string)getenv('DKHP_DB_PASS') : '';
```

```php
// Trong config/db.php
$host     = 'localhost';
$dbname   = 'dkhp_ctu';
$username = 'root';
$password = '';
```

### Bước 3: Khởi động XAMPP, tạo cơ sở dữ liệu & import `schema.sql`
1. Mở **XAMPP Control Panel**, nhấn **Start** cho **Apache** và **MySQL**.
2. Truy cập `http://localhost/phpmyadmin`.
3. Vào tab **Import** (Nhập), chọn file `database/schema.sql` rồi nhấn **Import** (file `schema.sql` đã có sẵn lệnh tạo cơ sở dữ liệu `dkhp_ctu` chuẩn `utf8mb4_unicode_ci` và toàn bộ bảng).

### Bước 4: Nạp dữ liệu mẫu (`seed.php`)
Mở Terminal / PowerShell tại thư mục gốc dự án (`C:\xampp\htdocs\dkhp_ctu`) và chạy lệnh:

```bash
C:\xampp\php\php.exe database/seed.php
```

> Script sẽ tự động tạo dữ liệu mẫu gồm đơn vị, 8 ngành đào tạo (KHHT mẫu 161 tín chỉ), cán bộ/giảng viên, 600 sinh viên (K47–K52), lịch sử học tập, lớp học phần và các đợt học vụ.

### Bước 5: Truy cập ứng dụng
Mở trình duyệt và truy cập:

```text
http://localhost/dkhp_ctu/
```

### Tài khoản mẫu để trải nghiệm
Tất cả tài khoản mẫu sau khi chạy `database/seed.php` có mật khẩu mặc định là **`123456`** (đã được mã hóa BCrypt trong CSDL):

| Vai trò | Tên đăng nhập | Mật khẩu | Ghi chú |
| :--- | :--- | :--- | :--- |
| Quản trị Đào tạo | `QT001` | `123456` | Toàn quyền phân hệ Quản trị |
| Giảng viên & Cố vấn HT | `002625` | `123456` | Cố vấn lớp `DI2395A1` & giảng dạy |
| Sinh viên | `B2300001` | `123456` | Sinh viên K49 – Hệ thống thông tin |
