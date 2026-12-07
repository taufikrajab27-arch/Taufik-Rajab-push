# Flowchart Website EduStream

Dokumen ini menggambarkan alur utama website berdasarkan halaman dan endpoint yang tersedia. Diagram Mermaid dapat dibaca langsung di GitHub.

## 1. Alur keseluruhan website

```mermaid
flowchart TD
    Visitor[Pengunjung] --> Home[index.html - Beranda]
    Home --> Choose{Pilih tindakan}
    Choose -->|Buat akun| Register[register.php - Form pendaftaran]
    Choose -->|Masuk| LoginPage[masuk.html - Form masuk]
    Choose -->|Buka link tamu| GuestLink[guest-meeting.php - Form nama tamu]

    Register --> ValidateReg{Data valid?}
    ValidateReg -->|Tidak| RegisterError[Tampilkan kesalahan]
    RegisterError --> Register
    ValidateReg -->|Ya| SaveStudent[Simpan data mahasiswa dan akun]
    SaveStudent --> RegSuccess[Akun berhasil dibuat]
    RegSuccess --> LinkGoogle[Opsional: sambungkan Google dengan email terdaftar]
    RegSuccess --> LoginPage
    Register --> GoogleRegister[Daftar dengan Google]
    GoogleRegister --> VerifyGoogle[Verifikasi email Google]
    VerifyGoogle --> CreateGoogleAccount[Buat akun dasar dan sambungkan Google]
    CreateGoogleAccount --> ProfileGate

    LoginPage --> LoginMethod{Metode masuk}
    LoginMethod -->|Email/NIM dan kata sandi| VerifyCredentials[Validasi akun dan kata sandi]
    LoginMethod -->|Google| GoogleOAuth[oauth.php - OAuth Google]
    VerifyCredentials --> CredentialsOK{Kredensial valid?}
    CredentialsOK -->|Tidak| LoginError[Tampilkan pesan kesalahan]
    LoginError --> LoginPage
    CredentialsOK -->|Ya| TwoFA{Authenticator aktif?}
    GoogleOAuth --> GoogleVerified{Google terverifikasi dan email sudah terdaftar?}
    GoogleVerified -->|Tidak - login biasa| GoogleLoginError[Email belum terdaftar]
    GoogleLoginError --> Register
    GoogleVerified -->|Ya| LinkAccount[Sambungkan akun Google]
    LinkAccount --> TwoFA
    TwoFA -->|Ya| AuthCode[Masukkan kode 6 digit]
    AuthCode --> CodeOK{Kode valid?}
    CodeOK -->|Tidak| AuthCode
    CodeOK -->|Ya| ProfileGate[Periksa data wajib profil]
    TwoFA -->|Tidak| ProfileGate
    ProfileGate -->|Lengkap| Dashboard[Dashboard dapat digunakan]
    ProfileGate -->|Belum lengkap| RequiredProfile[Isi nama lengkap, NIM, program studi, semester, dan lokasi]
    RequiredProfile --> SaveRequiredProfile[Simpan kelengkapan profil]
    SaveRequiredProfile --> ProfileGate
    OptionalPhoto[Foto profil opsional] -.-> RequiredProfile

    Dashboard --> DashboardPages{Pilih menu}
    DashboardPages -->|Dashboard| Overview[Ringkasan meeting dan aktivitas]
    DashboardPages -->|Meetings| MeetingHub[Buat atau gabung meeting]
    DashboardPages -->|Statistik| Statistics[Statistik meeting]
    DashboardPages -->|Profil| Profile[Informasi dan kelengkapan profil]
    DashboardPages -->|Pengaturan| Settings[Preferensi akun dan meeting]
    Profile --> CompleteProfile{Profil lengkap?}
    CompleteProfile -->|Tidak| FillProfile[Lengkapi nama, NIM, studi, semester, dan lokasi]
    FillProfile --> ProfileAPI[meeting-api.php - Simpan profil]
    ProfileAPI --> Profile
    Profile --> AccountSecurity[account-security.php - Google Authenticator]
    AccountSecurity --> TOTPAction{Tindakan keamanan}
    TOTPAction -->|Aktifkan| Enroll[Daftarkan secret di aplikasi authenticator]
    Enroll --> ConfirmCode[Verifikasi kode 6 digit]
    ConfirmCode --> TOTPEnabled[Authenticator aktif]
    TOTPAction -->|Nonaktifkan| DisableCode[Masukkan kode saat ini]
    DisableCode --> TOTPDisabled[Authenticator nonaktif]

    MeetingHub --> MeetingAction{Tindakan meeting}
    MeetingAction -->|Buat meeting| CreateMeeting[meeting-api.php - Buat ruang]
    MeetingAction -->|Gabung dengan kode| JoinByCode[meeting-api.php - Validasi kode dan gabung]
    CreateMeeting --> DeviceSetup[meeting-setup.php - Persiapan perangkat]
    JoinByCode --> DeviceSetup
    DeviceSetup --> MeetingRoom[meeting.php - Ruang meeting]
    GuestLink --> GuestValidation{Nama dan tautan valid?}
    GuestValidation -->|Tidak| GuestError[Tampilkan kesalahan tautan/nama]
    GuestError --> GuestLink
    GuestValidation -->|Ya| Admission{Mode penerimaan tamu}
    Admission -->|Langsung| GuestSession[Buat sesi tamu dan peserta]
    Admission -->|Persetujuan host| GuestPending[Tunggu persetujuan host]
    GuestPending --> GuestDecision{Status permintaan}
    GuestDecision -->|Disetujui| GuestSession
    GuestDecision -->|Ditolak / meeting berakhir| GuestEnded[Tampilkan status berakhir]
    GuestPending -->|Batalkan| GuestCancel[Batalkan permintaan tamu]
    GuestSession --> DeviceSetup

    MeetingRoom --> MeetingFeatures{Aktivitas di ruang}
    MeetingFeatures -->|Kamera dan mikrofon| Media[Aktifkan/periksa perangkat]
    MeetingFeatures -->|Peserta| Participants[Sinkronkan peserta dan sinyal WebRTC]
    MeetingFeatures -->|Papan tulis| Whiteboard[Gambar dan sinkronkan melalui data channel]
    MeetingFeatures -->|Keluar| Leave[Keluar atau akhiri meeting]
```

## 2. Alur meeting dan koneksi peserta

```mermaid
flowchart TD
    Start[Anggota memilih buat atau gabung] --> CreateOrJoin{Buat atau gabung?}
    CreateOrJoin -->|Buat| Create[API membuat meeting, kode, dan link tamu]
    CreateOrJoin -->|Gabung| ValidateCode[API memvalidasi kode meeting]
    Create --> Setup[Halaman persiapan perangkat]
    ValidateCode --> MemberOK{Meeting aktif dan kode valid?}
    MemberOK -->|Tidak| JoinError[Tampilkan kesalahan]
    MemberOK -->|Ya| Setup
    Setup --> Preview{Tes perangkat?}
    Preview -->|Ya| RequestMedia[Minta izin kamera/mikrofon dan tampilkan pratinjau]
    Preview -->|Tidak| Enter[Masuk ke ruang]
    RequestMedia --> Enter
    Enter --> LoadRoom[Validasi sesi dan keanggotaan]
    LoadRoom --> Sync[Sinkronkan kehadiran dan daftar peserta]
    Sync --> Peer[Negosiasi WebRTC: offer/answer dan kandidat ICE]
    Peer --> Connected{Koneksi berhasil?}
    Connected -->|Ya| Live[Video, audio, peserta, dan papan tulis]
    Connected -->|Tidak| NetworkIssue[Tampilkan kendala jaringan/koneksi]
    Live --> Controls{Pilih kontrol}
    Controls -->|Mikrofon/kamera| MediaControl[Perbarui status perangkat]
    Controls -->|Berbagi layar| Screen[Mulai atau hentikan berbagi layar]
    Controls -->|Papan tulis| Draw[Gambar dan sinkronkan]
    Controls -->|Keluar| Leave[Anggota keluar]
    Controls -->|Akhiri| End[Host mengakhiri meeting untuk semua]
```

## 3. Alur tamu dari link undangan

```mermaid
flowchart TD
    OpenLink[Pengunjung membuka link tamu] --> CheckToken[Validasi token meeting]
    CheckToken --> TokenValid{Token valid dan meeting aktif?}
    TokenValid -->|Tidak| Invalid[Beritahu link tidak valid atau meeting berakhir]
    TokenValid -->|Ya| EnterName[Masukkan nama tamu]
    EnterName --> Submit[guest_join ke meeting-api.php]
    Submit --> Admission{Mode penerimaan}
    Admission -->|Langsung| CreateGuest[Buat sesi dan keanggotaan tamu]
    Admission -->|Persetujuan| Pending[Buat permintaan berstatus menunggu]
    Pending --> Poll[Periksa status secara berkala]
    Poll --> HostAction{Keputusan host}
    HostAction -->|Setujui| CreateGuest
    HostAction -->|Tolak| Denied[Beritahu permintaan ditolak]
    Pending -->|Tamu membatalkan| Cancel[Hapus permintaan tamu]
    Poll -->|Meeting berakhir| Invalid
    CreateGuest --> Setup[Persiapan perangkat]
    Setup --> Room[Masuk ke ruang meeting]
```

## 4. Fitur pendukung dashboard

```mermaid
flowchart LR
    Dashboard[Dashboard] --> Profile[Profil]
    Dashboard --> Meetings[Meetings]
    Dashboard --> Stats[Statistik]
    Dashboard --> Preferences[Pengaturan]
    Profile --> ProfileAPI[meeting-api.php: profile / complete_profile]
    Profile --> AvatarAPI[meeting-api.php: profile_avatar / delete_avatar]
    Preferences --> SettingsAPI[meeting-api.php: settings]
    Meetings --> CreateAPI[meeting-api.php: create]
    Meetings --> JoinAPI[meeting-api.php: join]
    Meetings --> AdmissionAPI[meeting-api.php: guest_admit]
    Stats --> Activity[Riwayat dan ringkasan aktivitas meeting]
```
