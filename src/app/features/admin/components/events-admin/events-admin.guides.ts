export interface EventFieldGuide {
  readonly title: string;
  readonly purpose: string;
  readonly howToFill: string;
  readonly example?: string;
}

export const EVENT_FIELD_GUIDES: Record<string, EventFieldGuide> = {
  // Tab 1: Thông tin cơ bản
  title: {
    title: 'Tên sự kiện nội bộ',
    purpose: 'Dùng để cán bộ tìm kiếm, phân biệt và theo dõi trong trang quản trị Admin (khách truy cập website sẽ không thấy tên này).',
    howToFill: 'Ghi rõ tên chương trình + thời gian/địa điểm tổ chức.',
    example: 'Hội thảo lộ trình Tokutei Ginou tháng 12/2026 - Trà Vinh',
  },
  category: {
    title: 'Danh mục sự kiện',
    purpose: 'Phân loại chủ đề để hệ thống gắn nhãn màu phân biệt và lọc đúng nhóm trên website.',
    howToFill: 'Chọn danh mục phù hợp nhất với nội dung thông báo (Hoạt động VieJap, Hội thảo, Khai giảng, Đơn hàng HOT...).',
  },
  displayTitle: {
    title: 'Tiêu đề hiển thị (Khách xem)',
    purpose: 'Là dòng tiêu đề lớn mà học viên/phụ huynh nhìn thấy trực tiếp trên Popup, Banner trang chủ hoặc Thanh thông báo.',
    howToFill: 'Viết ngắn gọn 40–60 ký tự, nêu ngay lợi ích hoặc điểm nổi bật nhất. Nếu để trống, hệ thống sẽ tự lấy Tên sự kiện nội bộ.',
    example: 'Cơ hội việc làm Tokutei lương đến 38 triệu/tháng',
  },
  summary: {
    title: 'Mô tả ngắn gọn',
    purpose: 'Hiển thị dưới tiêu đề trên Popup nhỏ, Thanh thông báo đầu trang và Thẻ danh sách sự kiện.',
    howToFill: 'Tóm tắt trong 1–2 câu súc tích (dưới 160 ký tự) về thời gian, ưu đãi hoặc điều kiện tham gia.',
    example: 'Tặng 100% lệ phí hồ sơ khi đăng ký phỏng vấn trực tiếp cùng xí nghiệp Nhật Bản.',
  },
  content: {
    title: 'Nội dung chi tiết',
    purpose: 'Xuất hiện khi khách xem Popup lớn giữa màn hình hoặc mở xem thông tin đầy đủ của sự kiện.',
    howToFill: 'Trình bày rõ ràng đối tượng phù hợp, quyền lợi, thời gian, địa điểm tổ chức và các lưu ý chuẩn bị hồ sơ.',
    example: 'Thời gian: 08:30 ngày 20/12/2026 · Địa điểm: Trụ sở VieJap Trà Vinh · Hỗ trợ tư vấn 1-1 miễn phí.',
  },
  coverImage: {
    title: 'Ảnh đại diện / Ảnh Popup',
    purpose: 'Là hình ảnh hiển thị trên Popup giữa màn hình, Popup góc nhỏ và Thẻ danh sách sự kiện.',
    howToFill: 'Tải lên ảnh rõ nét (JPG/PNG/WebP), khuyến nghị tỷ lệ ngang 16:9 hoặc 4:3, hạn chế quá nhiều chữ nhỏ gây khó đọc trên điện thoại.',
  },
  bannerImage: {
    title: 'Ảnh Banner ngang (cho Trang chủ)',
    purpose: 'Chỉ sử dụng khi bạn kích hoạt hình thức "4. Banner trên trang chủ".',
    howToFill: 'Tải ảnh khổ rộng tỷ lệ ngang đẹp mắt. Nếu để trống, website tự lấy Ảnh đại diện làm ảnh banner.',
  },
  linkToActivity: {
    title: 'Tích hợp với Góc hoạt động',
    purpose: 'Kết nối sự kiện này với bài viết tin tức đầy đủ bên mục Góc hoạt động.',
    howToFill: 'Đánh dấu chọn nếu muốn khách bấm vào sự kiện có thể chuyển qua đọc bài viết tường thuật/chi tiết bên Góc hoạt động.',
  },

  // Tab 2: Hình thức hiển thị
  formats_overview: {
    title: 'Cách chọn Hình thức hiển thị',
    purpose: 'Quyết định sự kiện sẽ xuất hiện ở vị trí nào trên website VieJap.',
    howToFill: 'Phải chọn ít nhất 1 hình thức (có thể chọn nhiều cùng lúc). Khuyến nghị thông báo quan trọng chọn Popup giữa màn hình + Danh sách sự kiện; tin nhắc nhẹ chọn Popup góc hoặc Thanh thông báo.',
  },
  format_popup_center: {
    title: 'Popup giữa màn hình',
    purpose: 'Bật hộp thoại nổi bật giữa màn hình ngay khi khách vừa vào website.',
    howToFill: 'Chọn bố cục Banner ở trên cho ảnh dọc/vuông hoặc Ngang PC cho ảnh rộng. Đặt số giây tự đóng nếu muốn tự ẩn, hoặc giữ 0 để khách tự đọc và đóng.',
  },
  format_popup_corner: {
    title: 'Popup góc màn hình',
    purpose: 'Thẻ nhỏ gọn ở góc dưới màn hình, không che nội dung khách đang đọc.',
    howToFill: 'Chọn góc dưới bên phải hoặc bên trái. Có thể bật tự thu gọn sau 5 giây để giữ giao diện thoáng trên điện thoại.',
  },
  format_top_bar: {
    title: 'Thanh thông báo đầu trang',
    purpose: 'Dải thông báo mỏng cố định sát mép trên cùng website, giúp khách thấy ngay mà không cản thao tác.',
    howToFill: 'Chọn màu nền đậm (như xanh navy/đỏ) đi kèm chữ trắng để độ tương phản cao, dễ đọc.',
  },
  format_index_banner: {
    title: 'Banner trên trang chủ',
    purpose: 'Khối banner lớn nằm trực tiếp trong bố cục Trang chủ mà không cần cửa sổ bật lên.',
    howToFill: 'Chọn vị trí chèn phù hợp (ví dụ: Dưới phần Hero đầu trang hoặc Dưới danh sách đơn hàng) và chọn phong cách màu hài hòa.',
  },
  format_floating_button: {
    title: 'Nút sự kiện nổi (FAB)',
    purpose: 'Hiển thị nút huy hiệu tròn có gắn số đếm sự kiện để khách bấm mở xem lại bất cứ lúc nào.',
    howToFill: 'Tích chọn khi muốn khách dễ dàng quay lại xem các sự kiện đang mở sau khi đã đóng Popup.',
  },
  format_list: {
    title: 'Hiển thị trong Danh sách sự kiện',
    purpose: 'Đưa sự kiện vào trang/ngăn kéo tổng hợp toàn bộ sự kiện đang hoạt động của VieJap.',
    howToFill: 'Nên bật mục này để mọi thông báo chính thức đều lưu vết trong danh sách công khai cho học viên tra cứu.',
  },

  // Tab 3: Nút hành động CTA
  cta_enabled: {
    title: 'Bật nút hành động (CTA)',
    purpose: 'Giúp học viên/khách xem bấm ngay vào nút trên Popup hoặc Banner để đăng ký tư vấn hoặc chuyển đến trang đích.',
    howToFill: 'Bật công tắc nếu muốn có nút bấm kêu gọi hành động; tắt nếu sự kiện chỉ nhằm mục đích thông báo thông tin.',
  },
  cta_actionType: {
    title: 'Mục đích hành động',
    purpose: 'Giúp hệ thống phân loại mục tiêu sự kiện và theo dõi hiệu quả lượt bấm (CTR).',
    howToFill: 'Chọn đúng hành động mong muốn như Đăng ký tham gia, Liên hệ tư vấn hoặc Xem đơn hàng.',
  },
  cta_label: {
    title: 'Nhãn hiển thị trên nút',
    purpose: 'Đoạn chữ nằm bên trong nút bấm mà khách sẽ thấy và nhấn vào.',
    howToFill: 'Dùng động từ rõ ràng, ngắn từ 2–5 chữ để nút đẹp và dễ bấm trên điện thoại.',
    example: 'Đăng ký tư vấn ngay / Xem đơn hàng mới',
  },
  cta_url: {
    title: 'Đường dẫn đích (URL / Anchor)',
    purpose: 'Trang web hoặc liên kết sẽ mở ra khi khách nhấn nút CTA.',
    howToFill: 'Nếu dẫn tới trang trong website VieJap hãy nhập đường dẫn bắt đầu bằng dấu "/"; nếu dẫn sang Zalo, Facebook hoặc Google Form hãy dán đầy đủ "https://...".',
    example: '/#lien-he, /don-hang, /form-hoc-vien hoặc https://zalo.me/0966966284',
  },
  cta_target: {
    title: 'Cách mở trang',
    purpose: 'Kiểm soát trang đích mở đè tab hiện tại hay mở tab trình duyệt mới.',
    howToFill: 'Chọn "Tab hiện tại" cho trang nội bộ VieJap; chọn "Tab mới" khi đường dẫn đi ra ngoài (Zalo, Facebook, Form).',
  },

  // Tab 4: Lịch & Phạm vi
  schedule_start: {
    title: 'Ngày giờ bắt đầu hiển thị',
    purpose: 'Hệ thống tự động bật hiển thị sự kiện đúng thời điểm đã hẹn (trạng thái chuyển sang Đang hiển thị).',
    howToFill: 'Giữ nguyên giờ hiện tại nếu muốn đăng chạy ngay, hoặc đặt lịch tương lai để chuẩn bị trước chiến dịch.',
  },
  schedule_end: {
    title: 'Ngày giờ kết thúc hiển thị',
    purpose: 'Website tự động ẩn sự kiện sau thời điểm này, tránh tình trạng tin hết hạn vẫn treo trên trang.',
    howToFill: 'Chọn thời điểm kết thúc sự kiện/hạn nộp hồ sơ. Để trống nếu thông báo không giới hạn thời gian kết thúc.',
  },
  delivery_priority: {
    title: 'Mức độ ưu tiên',
    purpose: 'Khi có nhiều sự kiện chạy cùng lúc, sự kiện ưu tiên cao sẽ xuất hiện trước tiên trên Popup và Danh sách.',
    howToFill: 'Chọn "Quan trọng" cho sự kiện tuyển gấp/khai giảng lớn; "Bình thường" cho lịch định kỳ.',
  },
  delivery_frequency: {
    title: 'Tần suất hiển thị Popup',
    purpose: 'Kiểm soát số lần Popup bật lên với cùng một người truy cập để tạo trải nghiệm dễ chịu.',
    howToFill: 'Khuyên chọn "Mỗi phiên truy cập một lần" hoặc "Mỗi ngày một lần". Chỉ chọn "Luôn hiển thị" khi có thông báo khẩn cấp.',
  },
  targeting_pages: {
    title: 'Phạm vi trang hiển thị',
    purpose: 'Chọn nơi sự kiện được phép xuất hiện (toàn website hoặc chỉ ở trang nhất định).',
    howToFill: 'Chọn "Toàn bộ website" để phủ rộng, hoặc bấm chọn riêng từng trang mục tiêu như Trang chủ, Đơn hàng, Góc hoạt động.',
  },
  targeting_audience: {
    title: 'Đối tượng hiển thị',
    purpose: 'Lọc nhóm người xem dựa trên trạng thái đăng nhập tài khoản.',
    howToFill: 'Chọn "Tất cả khách truy cập" cho sự kiện tuyển sinh và truyền thông công khai.',
  },
};
