-- ============================================================================
-- HỆ THỐNG QUẢN LÝ KẾ HOẠCH HỌC TẬP & ĐĂNG KÝ HỌC PHẦN (dkhp_ctu)
-- Trường Công nghệ Thông tin và Truyền thông - Đại học Cần Thơ (CICT - CTU)
-- Engine: InnoDB | Charset: utf8mb4 | Collation: utf8mb4_unicode_ci
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP DATABASE IF EXISTS dkhp_ctu;
CREATE DATABASE dkhp_ctu
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE dkhp_ctu;

-- ============================================================================
-- 1. ĐƠN VỊ, NGÀNH ĐÀO TẠO, KHÓA HỌC
-- ============================================================================

CREATE TABLE DON_VI (
    Ma_DV VARCHAR(20) NOT NULL,
    Ten_DV VARCHAR(150) NOT NULL,
    Loai_DV ENUM('Truong', 'Khoa', 'Phong_ban') NOT NULL,
    Nhom_khoa TINYINT NOT NULL DEFAULT 6,
    Email VARCHAR(120) NULL,
    SDT VARCHAR(25) NULL,
    PRIMARY KEY (Ma_DV),
    INDEX idx_dv_loai (Loai_DV),
    INDEX idx_dv_nhomkhoa (Nhom_khoa)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE NGANH_DAO_TAO (
    Ma_nganh VARCHAR(20) NOT NULL,
    Ten_nganh VARCHAR(150) NOT NULL,
    Ma_DV VARCHAR(20) NOT NULL,
    Khoi_nganh VARCHAR(10) NOT NULL DEFAULT 'V',
    Tong_tin_chi INT NOT NULL DEFAULT 161,
    Trinh_do VARCHAR(50) NOT NULL DEFAULT 'Kỹ sư',
    Thoi_gian_dao_tao DECIMAL(3,1) NOT NULL DEFAULT 4.5,
    PRIMARY KEY (Ma_nganh),
    INDEX idx_nganh_dv (Ma_DV),
    CONSTRAINT fk_nganh_donvi
        FOREIGN KEY (Ma_DV) REFERENCES DON_VI (Ma_DV)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE KHOA_HOC (
    Ma_khoa VARCHAR(10) NOT NULL,
    Nam_tuyen_sinh INT NOT NULL,
    Nam_ket_thuc_du_kien INT NOT NULL,
    PRIMARY KEY (Ma_khoa),
    UNIQUE KEY uq_khoahoc_nam (Nam_tuyen_sinh)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 2. XÁC THỰC 1 CỔNG & PHÂN QUYỀN CHUẨN CTU (RBAC)
-- ============================================================================

CREATE TABLE TAI_KHOAN (
    Ten_dang_nhap VARCHAR(30) NOT NULL,
    Mat_khau_hash VARCHAR(255) NOT NULL,
    Trang_thai ENUM('Hoat_dong', 'Khoa') NOT NULL DEFAULT 'Hoat_dong',
    Lan_dang_nhap_cuoi DATETIME NULL,
    PRIMARY KEY (Ten_dang_nhap),
    INDEX idx_tk_trangthai (Trang_thai)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE VAI_TRO (
    Ma_vai_tro VARCHAR(30) NOT NULL,
    Ten_vai_tro VARCHAR(100) NOT NULL,
    Mo_ta VARCHAR(255) NULL,
    PRIMARY KEY (Ma_vai_tro)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE PHAN_QUYEN (
    Ten_dang_nhap VARCHAR(30) NOT NULL,
    Ma_vai_tro VARCHAR(30) NOT NULL,
    PRIMARY KEY (Ten_dang_nhap, Ma_vai_tro),
    INDEX idx_pq_vaitro (Ma_vai_tro),
    CONSTRAINT fk_pq_taikhoan
        FOREIGN KEY (Ten_dang_nhap) REFERENCES TAI_KHOAN (Ten_dang_nhap)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_pq_vaitro
        FOREIGN KEY (Ma_vai_tro) REFERENCES VAI_TRO (Ma_vai_tro)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE CAN_BO (
    Ma_CB VARCHAR(20) NOT NULL,
    Ho_ten VARCHAR(120) NOT NULL,
    Hoc_ham_hoc_vi VARCHAR(50) NULL,
    Chuc_vu VARCHAR(120) NULL,
    Gioi_tinh ENUM('Nam', 'Nữ') NOT NULL DEFAULT 'Nam',
    Email VARCHAR(120) NOT NULL,
    SDT VARCHAR(25) NULL,
    Ma_DV VARCHAR(20) NOT NULL,
    PRIMARY KEY (Ma_CB),
    UNIQUE KEY uq_cb_email (Email),
    INDEX idx_cb_dv (Ma_DV),
    CONSTRAINT fk_cb_taikhoan
        FOREIGN KEY (Ma_CB) REFERENCES TAI_KHOAN (Ten_dang_nhap)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_cb_donvi
        FOREIGN KEY (Ma_DV) REFERENCES DON_VI (Ma_DV)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE LOP_CHUYEN_NGANH (
    Ma_lop_CN VARCHAR(20) NOT NULL,
    Ten_lop_CN VARCHAR(150) NOT NULL,
    Ma_nganh VARCHAR(20) NOT NULL,
    Ma_khoa VARCHAR(10) NOT NULL,
    Ma_CB_co_van VARCHAR(20) NULL,
    PRIMARY KEY (Ma_lop_CN),
    INDEX idx_lopcn_nganh_khoa (Ma_nganh, Ma_khoa),
    INDEX idx_lopcn_covan (Ma_CB_co_van),
    CONSTRAINT fk_lopcn_nganh
        FOREIGN KEY (Ma_nganh) REFERENCES NGANH_DAO_TAO (Ma_nganh)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_lopcn_khoa
        FOREIGN KEY (Ma_khoa) REFERENCES KHOA_HOC (Ma_khoa)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_lopcn_covan
        FOREIGN KEY (Ma_CB_co_van) REFERENCES CAN_BO (Ma_CB)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE SINH_VIEN (
    Ma_SV VARCHAR(20) NOT NULL,
    Ho_ten VARCHAR(120) NOT NULL,
    Ngay_sinh DATE NOT NULL,
    Gioi_tinh ENUM('Nam', 'Nữ') NOT NULL,
    Email VARCHAR(120) NOT NULL,
    SDT VARCHAR(25) NULL,
    Trang_thai_hoc ENUM('Dang_hoc', 'Canh_bao', 'Bao_luu', 'Tot_nghiep') NOT NULL DEFAULT 'Dang_hoc',
    Ma_lop_CN VARCHAR(20) NOT NULL,
    Ma_nganh VARCHAR(20) NOT NULL,
    Ma_khoa VARCHAR(10) NOT NULL,
    PRIMARY KEY (Ma_SV),
    UNIQUE KEY uq_sv_email (Email),
    INDEX idx_sv_lopcn (Ma_lop_CN),
    INDEX idx_sv_nganh_khoa (Ma_nganh, Ma_khoa),
    INDEX idx_sv_khoa_trangthai (Ma_khoa, Trang_thai_hoc),
    CONSTRAINT fk_sv_taikhoan
        FOREIGN KEY (Ma_SV) REFERENCES TAI_KHOAN (Ten_dang_nhap)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_sv_lopcn
        FOREIGN KEY (Ma_lop_CN) REFERENCES LOP_CHUYEN_NGANH (Ma_lop_CN)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sv_nganh
        FOREIGN KEY (Ma_nganh) REFERENCES NGANH_DAO_TAO (Ma_nganh)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_sv_khoa
        FOREIGN KEY (Ma_khoa) REFERENCES KHOA_HOC (Ma_khoa)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 3. HỌC PHẦN, TIÊN QUYẾT, CHƯƠNG TRÌNH ĐÀO TẠO & KHHT MẪU (161 TÍN CHỈ)
-- ============================================================================

CREATE TABLE MON_HOC (
    Ma_mon VARCHAR(20) NOT NULL,
    Ten_mon VARCHAR(200) NOT NULL,
    So_tin_chi TINYINT UNSIGNED NOT NULL,
    So_tiet_LT SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    So_tiet_TH SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    Khoi_kien_thuc ENUM('DAI_CUONG', 'CHUYEN_NGANH') NOT NULL,
    La_dieu_kien TINYINT(1) NOT NULL DEFAULT 0,
    Khong_tinh_GPA TINYINT(1) NOT NULL DEFAULT 0,
    Khong_xep_TKB TINYINT(1) NOT NULL DEFAULT 0,
    Ma_DV_quan_ly VARCHAR(20) NULL,
    Dieu_kien_tin_chi SMALLINT UNSIGNED NULL DEFAULT NULL,
    Trang_thai_mon ENUM('Dang_giang_day', 'Ngung_giang_day') NOT NULL DEFAULT 'Dang_giang_day',
    PRIMARY KEY (Ma_mon),
    INDEX idx_mon_dv (Ma_DV_quan_ly),
    INDEX idx_mon_khoi (Khoi_kien_thuc),
    INDEX idx_mon_ten (Ten_mon),
    INDEX idx_mon_trangthai (Trang_thai_mon),
    CONSTRAINT fk_mon_donvi
        FOREIGN KEY (Ma_DV_quan_ly) REFERENCES DON_VI (Ma_DV)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE YEU_CAU_TIEN_QUYET (
    Ma_mon VARCHAR(20) NOT NULL,
    Ma_mon_tien_quyet VARCHAR(20) NOT NULL,
    Loai_rang_buoc ENUM('Tien_quyet', 'Hoc_truoc', 'Song_hanh') NOT NULL DEFAULT 'Tien_quyet',
    PRIMARY KEY (Ma_mon, Ma_mon_tien_quyet),
    INDEX idx_tq_mon_tq (Ma_mon_tien_quyet),
    CONSTRAINT fk_tq_mon
        FOREIGN KEY (Ma_mon) REFERENCES MON_HOC (Ma_mon)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tq_mon_tq
        FOREIGN KEY (Ma_mon_tien_quyet) REFERENCES MON_HOC (Ma_mon)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE CHI_TIET_CTDT (
    Ma_nganh VARCHAR(20) NOT NULL,
    Ma_mon VARCHAR(20) NOT NULL,
    Bat_buoc TINYINT(1) NOT NULL DEFAULT 1,
    Nhom_tu_chon VARCHAR(50) NULL,
    PRIMARY KEY (Ma_nganh, Ma_mon),
    INDEX idx_ctdt_mon (Ma_mon),
    INDEX idx_ctdt_batbuoc (Ma_nganh, Bat_buoc),
    CONSTRAINT fk_ctdt_nganh
        FOREIGN KEY (Ma_nganh) REFERENCES NGANH_DAO_TAO (Ma_nganh)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_ctdt_mon
        FOREIGN KEY (Ma_mon) REFERENCES MON_HOC (Ma_mon)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE KHHT_MAU (
    Ma_nganh VARCHAR(20) NOT NULL,
    Hoc_ky_thu TINYINT UNSIGNED NOT NULL,
    Ma_mon VARCHAR(20) NOT NULL,
    PRIMARY KEY (Ma_nganh, Hoc_ky_thu, Ma_mon),
    UNIQUE KEY uq_khhtmau_nganh_mon (Ma_nganh, Ma_mon),
    INDEX idx_khhtmau_mon (Ma_mon),
    CONSTRAINT chk_khhtmau_hk CHECK (Hoc_ky_thu BETWEEN 1 AND 14),
    CONSTRAINT fk_khhtmau_nganh
        FOREIGN KEY (Ma_nganh) REFERENCES NGANH_DAO_TAO (Ma_nganh)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_khhtmau_mon
        FOREIGN KEY (Ma_mon) REFERENCES MON_HOC (Ma_mon)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 4. LỊCH HỌC VỤ ĐỘNG, QUY ĐỊNH ĐĂNG KÝ & THÔNG BÁO
-- ============================================================================

CREATE TABLE NAM_HOC (
    Ma_nam_hoc VARCHAR(10) NOT NULL,
    Ten_nam_hoc VARCHAR(20) NOT NULL,
    Nam_bat_dau INT NOT NULL,
    PRIMARY KEY (Ma_nam_hoc),
    UNIQUE KEY uq_namhoc_batdau (Nam_bat_dau)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE HOC_KY (
    Ma_HK VARCHAR(10) NOT NULL,
    Ten_HK VARCHAR(30) NOT NULL,
    Thu_tu TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (Ma_HK),
    UNIQUE KEY uq_hocky_thutu (Thu_tu)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE HOC_KY_NAM_HOC (
    Ma_nam_hoc VARCHAR(10) NOT NULL,
    Ma_HK VARCHAR(10) NOT NULL,
    Ngay_bat_dau DATE NOT NULL,
    Ngay_ket_thuc DATE NOT NULL,
    Trang_thai ENUM('Da_ket_thuc', 'Dang_hoc', 'Sap_toi') NOT NULL DEFAULT 'Sap_toi',
    PRIMARY KEY (Ma_nam_hoc, Ma_HK),
    INDEX idx_hknh_dates (Ngay_bat_dau, Ngay_ket_thuc),
    INDEX idx_hknh_trangthai (Trang_thai),
    CONSTRAINT fk_hknh_namhoc
        FOREIGN KEY (Ma_nam_hoc) REFERENCES NAM_HOC (Ma_nam_hoc)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_hknh_hocky
        FOREIGN KEY (Ma_HK) REFERENCES HOC_KY (Ma_HK)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE DOT_HOC_VU (
    Ma_dot INT AUTO_INCREMENT NOT NULL,
    Ten_dot VARCHAR(200) NOT NULL,
    Loai_dot ENUM('LAP_KHHT', 'DANG_KY_HOC_PHAN', 'RUT_HOC_PHAN', 'NHAP_DIEM') NOT NULL,
    Ma_nam_hoc VARCHAR(10) NOT NULL,
    Ma_HK VARCHAR(10) NOT NULL,
    Khoa_ap_dung VARCHAR(50) NOT NULL DEFAULT 'ALL',
    Nhom_khoa TINYINT NULL,
    Thoi_gian_bat_dau DATETIME NOT NULL,
    Thoi_gian_ket_thuc DATETIME NOT NULL,
    Trang_thai ENUM('Mo', 'Dong') NOT NULL DEFAULT 'Mo',
    Ghi_chu TEXT NULL,
    PRIMARY KEY (Ma_dot),
    INDEX idx_dot_loai_time (Loai_dot, Trang_thai, Thoi_gian_bat_dau, Thoi_gian_ket_thuc),
    INDEX idx_dot_hk (Ma_nam_hoc, Ma_HK),
    CONSTRAINT fk_dot_hknh
        FOREIGN KEY (Ma_nam_hoc, Ma_HK) REFERENCES HOC_KY_NAM_HOC (Ma_nam_hoc, Ma_HK)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE QUY_DINH_DANG_KY (
    Ma_nam_hoc VARCHAR(10) NOT NULL,
    Ma_HK VARCHAR(10) NOT NULL,
    Tin_chi_toi_da INT NOT NULL DEFAULT 20,
    Tin_chi_toi_da_canh_bao INT NOT NULL DEFAULT 14,
    Kiem_tra_tien_quyet TINYINT(1) NOT NULL DEFAULT 1,
    Kiem_tra_trung_lich TINYINT(1) NOT NULL DEFAULT 1,
    Hien_thi_hoc_phi TINYINT(1) NOT NULL DEFAULT 1,
    Noi_dong_hoc_phi VARCHAR(255) NOT NULL DEFAULT '90 Lý Tự Trọng - TP. Cần Thơ',
    Mo_ta_nhom_khoa TEXT NULL,
    PRIMARY KEY (Ma_nam_hoc, Ma_HK),
    CONSTRAINT fk_qddk_hknh
        FOREIGN KEY (Ma_nam_hoc, Ma_HK) REFERENCES HOC_KY_NAM_HOC (Ma_nam_hoc, Ma_HK)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE THONG_BAO (
    Ma_TB INT AUTO_INCREMENT NOT NULL,
    Tieu_de VARCHAR(255) NOT NULL,
    Noi_dung TEXT NOT NULL,
    Noi_bat TINYINT(1) NOT NULL DEFAULT 0,
    Ngay_dang DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Nguoi_dang VARCHAR(20) NOT NULL,
    Hien_thi TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (Ma_TB),
    INDEX idx_tb_hienthi (Hien_thi, Noi_bat, Ngay_dang),
    CONSTRAINT fk_tb_canbo
        FOREIGN KEY (Nguoi_dang) REFERENCES CAN_BO (Ma_CB)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 5. KHHT CÁ NHÂN, PHÒNG HỌC, LỚP HỌC PHẦN, LỊCH HỌC, ĐĂNG KÝ & HỌC PHÍ
-- ============================================================================

CREATE TABLE KE_HOACH_HOC_TAP (
    Ma_KH VARCHAR(30) NOT NULL,
    Ma_SV VARCHAR(20) NOT NULL,
    Ngay_tao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    Lan_cap_nhat_cuoi DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_KH),
    UNIQUE KEY uq_khht_sv (Ma_SV),
    CONSTRAINT fk_khht_sv
        FOREIGN KEY (Ma_SV) REFERENCES SINH_VIEN (Ma_SV)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE CHI_TIET_KHHT (
    Ma_KH VARCHAR(30) NOT NULL,
    Ma_nam_hoc VARCHAR(10) NOT NULL,
    Ma_HK VARCHAR(10) NOT NULL,
    Ma_mon VARCHAR(20) NOT NULL,
    La_cai_thien TINYINT(1) NOT NULL DEFAULT 0,
    Ngay_them DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_KH, Ma_nam_hoc, Ma_HK, Ma_mon),
    INDEX idx_ctkhht_nhucau (Ma_nam_hoc, Ma_HK, Ma_mon),
    INDEX idx_ctkhht_mon (Ma_mon),
    CONSTRAINT fk_ctkhht_kh
        FOREIGN KEY (Ma_KH) REFERENCES KE_HOACH_HOC_TAP (Ma_KH)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_ctkhht_hknh
        FOREIGN KEY (Ma_nam_hoc, Ma_HK) REFERENCES HOC_KY_NAM_HOC (Ma_nam_hoc, Ma_HK)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_ctkhht_mon
        FOREIGN KEY (Ma_mon) REFERENCES MON_HOC (Ma_mon)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE PHONG_HOC (
    Ma_phong VARCHAR(30) NOT NULL,
    Ten_phong VARCHAR(120) NOT NULL,
    Khu_nha VARCHAR(100) NOT NULL,
    Suc_chua INT NOT NULL,
    Loai_phong ENUM('Ly_thuyet', 'Thuc_hanh', 'San_bai_GDTC', 'Khu_GDQP', 'Hoi_truong_Ao') NOT NULL,
    Trang_thai_phong ENUM('Dang_su_dung', 'Tam_ngung') NOT NULL DEFAULT 'Dang_su_dung',
    PRIMARY KEY (Ma_phong),
    INDEX idx_phong_loai (Loai_phong, Suc_chua),
    INDEX idx_phong_trangthai (Trang_thai_phong)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE LOP_HOC_PHAN (
    Ma_lop VARCHAR(30) NOT NULL,
    Ma_nhom VARCHAR(10) NOT NULL,
    Ma_mon VARCHAR(20) NOT NULL,
    Ma_nam_hoc VARCHAR(10) NOT NULL,
    Ma_HK VARCHAR(10) NOT NULL,
    Si_so_toi_thieu INT NOT NULL DEFAULT 15,
    Si_so_toi_da INT NOT NULL DEFAULT 40,
    Si_so_hien_tai INT NOT NULL DEFAULT 0,
    Khong_xep_TKB TINYINT(1) NOT NULL DEFAULT 0,
    Tuan_hoc VARCHAR(60) NULL,
    Trang_thai_lop ENUM('Dang_mo', 'Day', 'Da_huy', 'Da_chot_diem') NOT NULL DEFAULT 'Dang_mo',
    Ty_le_qua_trinh TINYINT UNSIGNED NOT NULL DEFAULT 40,
    Da_chot_diem TINYINT(1) NOT NULL DEFAULT 0,
    Ngay_chot_diem DATETIME NULL DEFAULT NULL,
    Nguoi_tao VARCHAR(20) NULL,
    Ngay_tao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_lop),
    UNIQUE KEY uq_lhp_hk_mon_nhom (Ma_nam_hoc, Ma_HK, Ma_mon, Ma_nhom),
    INDEX idx_lhp_hk_mon (Ma_nam_hoc, Ma_HK, Ma_mon),
    INDEX idx_lhp_mon (Ma_mon),
    INDEX idx_lhp_trangthai (Ma_nam_hoc, Ma_HK, Trang_thai_lop),
    CONSTRAINT fk_lhp_mon
        FOREIGN KEY (Ma_mon) REFERENCES MON_HOC (Ma_mon)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_lhp_hknh
        FOREIGN KEY (Ma_nam_hoc, Ma_HK) REFERENCES HOC_KY_NAM_HOC (Ma_nam_hoc, Ma_HK)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_lhp_nguoitao
        FOREIGN KEY (Nguoi_tao) REFERENCES CAN_BO (Ma_CB)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE LICH_HOC (
    Ma_lich INT AUTO_INCREMENT NOT NULL,
    Ma_lop VARCHAR(30) NOT NULL,
    Thu TINYINT UNSIGNED NOT NULL,
    Tiet_bat_dau TINYINT UNSIGNED NOT NULL,
    So_tiet TINYINT UNSIGNED NOT NULL,
    Ma_phong VARCHAR(30) NOT NULL,
    PRIMARY KEY (Ma_lich),
    INDEX idx_lich_lop (Ma_lop),
    INDEX idx_lich_phong_slot (Ma_phong, Thu, Tiet_bat_dau),
    CONSTRAINT chk_lich_thu CHECK (Thu BETWEEN 2 AND 8),
    CONSTRAINT chk_lich_tiet CHECK (Tiet_bat_dau BETWEEN 1 AND 12),
    CONSTRAINT fk_lich_lop
        FOREIGN KEY (Ma_lop) REFERENCES LOP_HOC_PHAN (Ma_lop)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_lich_phong
        FOREIGN KEY (Ma_phong) REFERENCES PHONG_HOC (Ma_phong)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE GIANG_DAY (
    Ma_lop VARCHAR(30) NOT NULL,
    Ma_CB VARCHAR(20) NOT NULL,
    PRIMARY KEY (Ma_lop, Ma_CB),
    INDEX idx_gd_cb (Ma_CB),
    CONSTRAINT fk_gd_lop
        FOREIGN KEY (Ma_lop) REFERENCES LOP_HOC_PHAN (Ma_lop)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_gd_cb
        FOREIGN KEY (Ma_CB) REFERENCES CAN_BO (Ma_CB)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE DANG_KY_HOC_PHAN (
    Ma_phieu VARCHAR(40) NOT NULL,
    Ma_SV VARCHAR(20) NOT NULL,
    Ma_nam_hoc VARCHAR(10) NOT NULL,
    Ma_HK VARCHAR(10) NOT NULL,
    Thoi_gian_cap_nhat DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_phieu),
    UNIQUE KEY uq_dkhp_sv_hk (Ma_SV, Ma_nam_hoc, Ma_HK),
    INDEX idx_dkhp_hk (Ma_nam_hoc, Ma_HK),
    CONSTRAINT fk_dkhp_sv
        FOREIGN KEY (Ma_SV) REFERENCES SINH_VIEN (Ma_SV)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_dkhp_hknh
        FOREIGN KEY (Ma_nam_hoc, Ma_HK) REFERENCES HOC_KY_NAM_HOC (Ma_nam_hoc, Ma_HK)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE CHI_TIET_DANG_KY (
    Ma_phieu VARCHAR(40) NOT NULL,
    Ma_lop VARCHAR(30) NOT NULL,
    Trang_thai_DK ENUM('Cho_dang_ky', 'Da_dang_ky', 'Da_rut') NOT NULL DEFAULT 'Da_dang_ky',
    Diem_qua_trinh DECIMAL(4,1) NULL DEFAULT NULL,
    Diem_cuoi_ky DECIMAL(4,1) NULL DEFAULT NULL,
    Diem_so DECIMAL(4,2) NULL,
    Diem_chu VARCHAR(5) NULL,
    Diem_he_4 DECIMAL(3,2) NULL,
    La_diem_mien TINYINT(1) NOT NULL DEFAULT 0,
    Trang_thai_qua_mon ENUM('Dang_hoc', 'Dat', 'Khong_dat', 'Rut_HP', 'Mien') NOT NULL DEFAULT 'Dang_hoc',
    Thoi_gian_DK DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_phieu, Ma_lop),
    INDEX idx_ctdk_lop (Ma_lop),
    INDEX idx_ctdk_trangthai (Trang_thai_DK, Trang_thai_qua_mon),
    CONSTRAINT fk_ctdk_phieu
        FOREIGN KEY (Ma_phieu) REFERENCES DANG_KY_HOC_PHAN (Ma_phieu)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_ctdk_lop
        FOREIGN KEY (Ma_lop) REFERENCES LOP_HOC_PHAN (Ma_lop)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE CAU_HINH_HOC_PHI (
    Ma_nam_hoc VARCHAR(10) NOT NULL,
    Ma_HK VARCHAR(10) NOT NULL,
    Khoi_nganh VARCHAR(10) NOT NULL,
    Khoi_kien_thuc ENUM('DAI_CUONG', 'CHUYEN_NGANH') NOT NULL,
    Don_gia_tin_chi DECIMAL(12,0) NOT NULL,
    Muc_mien_giam_mac_dinh DECIMAL(12,0) NOT NULL DEFAULT 0,
    PRIMARY KEY (Ma_nam_hoc, Ma_HK, Khoi_nganh, Khoi_kien_thuc),
    CONSTRAINT fk_chhp_hknh
        FOREIGN KEY (Ma_nam_hoc, Ma_HK) REFERENCES HOC_KY_NAM_HOC (Ma_nam_hoc, Ma_HK)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE THANH_TOAN_HOC_PHI (
    Ma_TT INT AUTO_INCREMENT NOT NULL,
    Ma_SV VARCHAR(20) NOT NULL,
    Ma_nam_hoc VARCHAR(10) NOT NULL,
    Ma_HK VARCHAR(10) NOT NULL,
    So_tien_da_dong DECIMAL(12,0) NOT NULL DEFAULT 0,
    Ngay_dong DATETIME NULL,
    Ghi_chu VARCHAR(255) NULL,
    PRIMARY KEY (Ma_TT),
    UNIQUE KEY uq_tthp_sv_hk (Ma_SV, Ma_nam_hoc, Ma_HK),
    INDEX idx_tthp_hk (Ma_nam_hoc, Ma_HK),
    CONSTRAINT fk_tthp_sv
        FOREIGN KEY (Ma_SV) REFERENCES SINH_VIEN (Ma_SV)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tthp_hknh
        FOREIGN KEY (Ma_nam_hoc, Ma_HK) REFERENCES HOC_KY_NAM_HOC (Ma_nam_hoc, Ma_HK)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE LICH_SHCVHT (
    Ma_lich_SH INT AUTO_INCREMENT NOT NULL,
    Ma_lop_CN VARCHAR(20) NOT NULL,
    Ma_nam_hoc VARCHAR(10) NOT NULL,
    Ma_HK VARCHAR(10) NOT NULL,
    Thu TINYINT UNSIGNED NOT NULL,
    Tiet_bat_dau TINYINT UNSIGNED NOT NULL DEFAULT 9,
    So_tiet TINYINT UNSIGNED NOT NULL DEFAULT 1,
    Ma_phong VARCHAR(30) NOT NULL,
    Tuan_sinh_hoat VARCHAR(80) NOT NULL DEFAULT '3,7,11',
    Ghi_chu VARCHAR(255) NULL,
    PRIMARY KEY (Ma_lich_SH),
    UNIQUE KEY uq_shcvht_lop_term (Ma_lop_CN, Ma_nam_hoc, Ma_HK),
    INDEX idx_shcvht_term_slot (Ma_nam_hoc, Ma_HK, Thu, Tiet_bat_dau, Ma_phong),
    CONSTRAINT chk_shcvht_thu CHECK (Thu BETWEEN 2 AND 7),
    CONSTRAINT chk_shcvht_tiet CHECK (Tiet_bat_dau IN (9, 10)),
    CONSTRAINT chk_shcvht_sotiet CHECK (So_tiet = 1),
    CONSTRAINT fk_shcvht_lopcn
        FOREIGN KEY (Ma_lop_CN) REFERENCES LOP_CHUYEN_NGANH (Ma_lop_CN)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_shcvht_hknh
        FOREIGN KEY (Ma_nam_hoc, Ma_HK) REFERENCES HOC_KY_NAM_HOC (Ma_nam_hoc, Ma_HK)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_shcvht_phong
        FOREIGN KEY (Ma_phong) REFERENCES PHONG_HOC (Ma_phong)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE TU_VAN_HOC_VU (
    Ma_tu_van INT AUTO_INCREMENT NOT NULL,
    Ma_SV VARCHAR(20) NOT NULL,
    Ma_CB VARCHAR(20) NOT NULL,
    Ma_nam_hoc VARCHAR(10) NOT NULL,
    Ma_HK VARCHAR(10) NOT NULL,
    Noi_dung TEXT NOT NULL,
    Muc_do ENUM('Thong_thuong', 'Canh_bao') NOT NULL DEFAULT 'Thong_thuong',
    Ngay_tao DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Ma_tu_van),
    INDEX idx_tv_sv_ngay (Ma_SV, Ngay_tao),
    INDEX idx_tv_cb_hk (Ma_CB, Ma_nam_hoc, Ma_HK),
    CONSTRAINT fk_tv_sv
        FOREIGN KEY (Ma_SV) REFERENCES SINH_VIEN (Ma_SV)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tv_cb
        FOREIGN KEY (Ma_CB) REFERENCES CAN_BO (Ma_CB)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_tv_hknh
        FOREIGN KEY (Ma_nam_hoc, Ma_HK) REFERENCES HOC_KY_NAM_HOC (Ma_nam_hoc, Ma_HK)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
