<?php
// Lớp 1 kiểm tra bản dịch (multilang/includes/qa.php)
$pp = function ( $s, $o ) { return DB_ML_QA::pairs( 'string', array( 'text' => $s ), array( 'text' => $o ) ); };
$hard = function ( $s, $o, $lang ) use ( $pp ) { return (bool) DB_ML_QA::hard( DB_ML_QA::check( $pp( $s, $o ), $lang ) ); };

t( 'bản dịch rỗng là lỗi nặng', $hard( 'Giá Bitcoin tăng mạnh', '', 'en' ) );
t( 'chưa dịch (giống hệt bản gốc) là lỗi nặng', $hard( 'Giá Bitcoin tăng mạnh hôm nay', 'Giá Bitcoin tăng mạnh hôm nay', 'en' ) );
t( 'bản en lẫn chữ Hán là lỗi nặng', $hard( 'Giá Bitcoin tăng mạnh', 'Bitcoin price 上涨 sharply', 'en' ) );
t( 'lời thừa của model là lỗi nặng', $hard( 'Giá Bitcoin tăng mạnh', 'Here is the translation: Bitcoin price surges', 'en' ) );
t( 'bản zh không có chữ Hán là lỗi nặng', $hard( 'Giá Bitcoin tăng mạnh trong tuần này', 'Bitcoin price surges this week strongly', 'zh' ) );
t( 'bản dịch tốt không có lỗi nặng', ! $hard( 'Giá Bitcoin tăng mạnh', 'Bitcoin price surges', 'en' ) );
t( 'tiếng Pháp có ê không bị coi là tiếng Việt', ! $hard( 'Giá Bitcoin có thể tăng', 'Le prix du Bitcoin peut être en hausse', 'fr' ) );

$p = DB_ML_QA::pairs( 'post', array( 'title' => 'A', 'content' => '<p>Một</p><p>Hai</p>' ), array( 'title' => 'B', 'content' => '<p>One</p>' ) );
t( 'số khối nội dung lệch -> không khớp', ! $p['aligned'] );

// Bản dịch chỉ được dịch, không thêm chữ (lỗi thật đã gặp trên site 12/2026)
t( 'thêm năm là lỗi nặng', $hard( 'Cổ phiếu Tesla giảm 10% trong phiên 7/12.', '2023年12月7日、テスラの株価は10%下落した。', 'ja' ) );
t( 'năm có trong bản gốc thì không sao', ! $hard( 'Sau lần cắt ngày 3/1/2001, quỹ giảm 41%.', '2001年1月3日の利下げ後、ファンドは41%下落した。', 'ja' ) );
t( 'trả lời câu hỏi thay vì dịch là lỗi nặng', $hard( 'Robotec.ai làm gì?', 'Robotec.ai は、暗号資産の取引所で利用可能な自動取引ロボットを提供しています。', 'ja' ) );
t( 'dịch câu hỏi thành câu hỏi thì đạt', ! $hard( 'Robotec.ai làm gì?', 'Robotec.aiは何をしているのか？', 'ja' ) );
t( 'lặp vòng là lỗi nặng', $hard( 'SpaceX hướng tới đưa con người lên sao Hỏa.', str_repeat( 'SpaceXは、スターリンクのグローバル展開と、軌道上にデータセンターを建設するなど、', 4 ), 'ja' ) );
t( 'bản ja là tiếng Trung (đoạn dài, không có kana) là lỗi nặng', $hard( 'Đà chậm lại rõ nhất trong vài tháng gần đây. Phiên 8/12, S&P 500 giảm 1,02%, xuống 7.222,54 điểm. Mức này thấp hơn nhiều so với đỉnh 52 tuần.', '最近数月来，这一趋势明显放缓。12月8日，标普500指数下跌1.02%，收于7,222.54点。该水平远低于52周高点7,844.52点，但仍高于52周低点6,316.91点。', 'ja' ) );
t( 'cụm danh từ tiếng Nhật toàn chữ Hán thì đạt', ! $hard( 'Phí giao ngay, Phí futures, Phí nạp tiền, Phí rút tiền', '即時手数料、先物手数料、入金手数料、出金手数料', 'ja' ) );
t( 'bản ko là tiếng Anh là lỗi nặng', $hard( 'Toàn bộ nội dung được đăng tải trên Nền tảng chỉ nhằm mục đích tham khảo chung.', 'The content posted on the Platform is for general reference purposes only.', 'ko' ) );
t( 'link tự thêm là lỗi nặng', $hard( 'Giá Solana hồi lên 60 USD.', 'Solana price rebounds to $60. https://www.coindesk.com/markets/2024/07/15/x/', 'en' ) );
t( 'chữ của lời nhắc lọt vào là lỗi nặng', $hard( 'Doanh thu quý tăng 45% lên 13,38 tỷ USD.', '问题：标签错位：缺少[‘&’]。请返回完整修正后的翻译。', 'zh' ) );
t( 'số 1.900 không bị coi là năm', ! $hard( 'Có khoảng 1.900 khách hàng lớn.', '拥有约1900家大客户。', 'zh' ) );
t( 'câu hỏi dịch thành cụm "lý do" thì đạt', ! $hard( 'Vì sao Michael Saylor gây tranh cãi?', 'マイケル・セイラーが論争を引き起こした理由', 'ja' ) );
t( 'chữ giao diện nói về dịch/tag thì không phải lỗi', ! $hard( 'Gắn tag coin cho tất cả bài viết', '为所有文章添加代币标签', 'zh' ) && ! $hard( 'Đang dịch', 'Em tradução', 'pt' ) );
t( '"dán nhãn" dịch thành 标签 thì không phải lỗi', ! $hard( 'Router được dán nhãn "bảo vệ bởi GPT".', '该路由器被贴上"由 GPT 保护"的标签。', 'zh' ) );
t( '"giao dịch" không phải "dịch": lộ lời nhắc vẫn bị bắt', $hard( 'Khối lượng giao dịch tăng mạnh.', '问题：标签错位。请返回完整修正后的翻译。', 'zh' ) );
t( 'mất mã có số (H200) là lỗi nặng', $hard( 'Huawei Ascend 950 cạnh tranh với H200 của Nvidia.', 'Huawei Ascend 950 competes with Nvidia chips.', 'en' ) );
t( 'phiên âm tên nhưng giữ phần số thì đạt', ! $hard( 'Bitcoin2X gồm những gì?', '비트코인2X에는 무엇이 포함되어 있나요?', 'ko' ) );
t( 'giờ 14h đổi thành 14時 thì đạt', ! $hard( 'Fed công bố quyết định lúc 14h ngày 9/12.', 'FRBは12月9日14時に決定を発表する。', 'ja' ) );
t( 'bỏ sót phần lớn đoạn là lỗi nặng', $hard( 'Toàn bộ nội dung được đăng tải trên Nền tảng bao gồm bài phân tích, tin tức thị trường, biểu đồ giá, dữ liệu on-chain và đánh giá dự án chỉ nhằm mục đích tham khảo.', '内容仅供参考。', 'zh' ) );
t( 'thêm cả đoạn dài là lỗi nặng', $hard( 'Giá Bitcoin hôm nay tăng rất mạnh.', 'Bitcoin price surged strongly today as institutional investors poured billions into spot ETFs, while analysts warned that the rally could fade quickly if the Federal Reserve keeps rates higher for longer than markets expect.', 'en' ) );
t( 'biến %s trước mã không bị coi là mã', ! $hard( 'Khối lượng giao dịch %s4h', 'Объём торгов %s4ч', 'ru' ) );

// Số sai cỡ 10 / 1000 lần (tiêu đề tiếng Trung đã đăng sai, 19/12/2026)
t( '3.000 tỷ -> 3000亿 (thiếu 10 lần) là lỗi nặng', $hard( 'Cổ phiếu Nvidia mất gần 3.000 tỷ USD vốn hóa', '英伟达股价损失近3000亿美元市值', 'zh' ) );
t( '3.000 tỷ -> 3万亿 thì đạt', ! $hard( 'Cổ phiếu Nvidia mất gần 3.000 tỷ USD vốn hóa', '英伟达股价损失近3万亿美元市值', 'zh' ) );
t( '9,5 tỷ -> 950 億 (gấp 10 lần) là lỗi nặng', $hard( 'Nguồn cung USDT trên TRON tăng 9,5 tỷ USD', 'TRON 上的 USDT 供應量增加了 950 億美元', 'zh-tw' ) );
t( 'chép dấu chấm hàng nghìn kiểu Việt là lỗi nặng', $hard( 'Cá voi Bitcoin gom 45.931 BTC trong 5 ngày', '比特币巨鲸5天内买入45.931枚比特币', 'zh' ) && $hard( 'Mua thêm 5.249 SOL', 'Buys another 5.249 SOL', 'en' ) );
t( '45.931 -> 45,931 thì đạt', ! $hard( 'Cá voi Bitcoin gom 45.931 BTC trong 5 ngày', '比特币巨鲸5天内买入45,931枚比特币', 'zh' ) );
t( 'giữ dấu chấm hàng nghìn ở tiếng Tây Ban Nha thì đạt', ! $hard( 'Cá voi Bitcoin gom 45.931 BTC trong 5 ngày', 'Las ballenas acumulan 45.931 BTC en 5 días', 'es' ) );
t( '6,34 triệu -> 6,3400萬 (dấu phẩy sai chỗ) là lỗi nặng', $hard( 'Lộ khóa công khai lên 6,34 triệu BTC', '公開金鑰曝光的比特幣達6,3400萬枚', 'zh-tw' ) );
t( '6,34 triệu -> 634萬 thì đạt', ! $hard( 'Lộ khóa công khai lên 6,34 triệu BTC', '公開金鑰曝光的比特幣達634萬枚', 'zh-tw' ) );
t( 'khoảng "289 đến 293 triệu" -> 2.89億至2.93億 thì đạt', ! $hard( 'Dòng tiền rút ra trong khoảng 289 đến 293 triệu USD', '流出金額介於2.89億至2.93億美元之間', 'zh-tw' ) );
t( '百萬 tiếng Trung phồn thể được hiểu là triệu', ! $hard( 'Nạp vào 7,61 triệu USD', '存入了7.61百萬美元', 'zh-tw' ) );
t( 'Billion tiếng Đức là nghìn tỷ', ! $hard( 'Vốn hóa crypto khoảng 1,68 nghìn tỷ USD', 'Die Marktkapitalisierung liegt bei 1,68 Billion US-Dollar', 'de' ) );
t( '1,8 lần viết thành %180 thì đạt', ! $hard( 'GPU Vera nhanh hơn tới 1,8 lần các CPU x86', 'Vera, x86 CPU\'lardan %180 hızlı', 'tr' ) );
t( '千瓦时 là kWh, không phải nghìn', ! $hard( 'Bản này dùng pin lithium-ion 44 kWh đặt dưới hai ghế', '该版本配备44千瓦时的锂离子电池，位于两个座椅下方', 'zh' ) );
t( '"90 a 94.000 millones" = 90 đến 94 tỷ thì đạt', ! $hard( 'Nguồn cung vẫn nằm trong vùng 90 đến 94 tỷ USD', 'El suministro sigue entre 90 y 94.000 millones de dólares', 'es' ) );
t( 'khoảng khác đơn vị "$100,000 to $3 million" thì đạt', ! $hard( 'Mức vé phổ biến là 100.000 USD đến 3 triệu USD', 'The typical check size was $100,000 to $3 million', 'en' ) );
t( 'số hiệu luật chép nguyên thì đạt', ! $hard( 'Thượng viện thông qua dự luật PL 4.932/2023, sửa Luật 14.478', 'The Senate passed bill PL 4.932/2023, amending Law 14.478', 'en' ) && ! $hard( 'Dự luật sửa Luật 14.478', '該法案修訂第14,478號法律', 'zh-tw' ) );
t( 'có số hiệu luật vẫn bắt số tiền sai', $hard( 'Luật 14.478 thu 3.000 tỷ USD', '第14.478号法律征收3000亿美元', 'zh' ) );
t( 'm là mét, không phải triệu', ! $hard( 'Bức tường cao khoảng 19,5 m, diện tích 5.000 m²', '約19.5メートルの壁、面積は5,000平方メートル', 'ja' ) && ! $hard( 'Dự án rộng hơn 5.000 m²', 'Proyectos de más de 5.000 metros cuadrados', 'es' ) );
t( '$5m vẫn là 5 triệu', ! $hard( 'Quỹ rót 5 triệu USD', 'The fund invested $5m', 'en' ) && $hard( 'Quỹ rót 50 triệu USD', 'The fund invested $5m', 'en' ) );
t( 'số hồ sơ chép nguyên thì đạt', ! $hard( 'Dự luật thuế box 3 (hồ sơ 36.748)', 'The box 3 tax bill (file 36.748)', 'en' ) );

// Bản gốc tiếng Anh (22/12/2026: tiếng Anh thành ngôn ngữ gốc của bài viết)
$hard_en = function ( $s, $o, $lang ) { foreach ( DB_ML_QA::check( DB_ML_QA::pairs( 'post', array( 'title' => $s ), array( 'title' => $o ) ), $lang, 'en' ) as $i ) { if ( $i['level'] === 'hard' ) { return true; } } return false; };
t( 'en: "Q3 GDP" -> "GDP quý III" thì đạt', ! $hard_en( 'Bitcoin faces Q3 GDP and thin liquidity', 'Bitcoin đối mặt GDP quý III và thanh khoản mỏng', 'vi' ) );
t( 'en: "near-900-page" -> "gần 900 trang" thì đạt', ! $hard_en( 'The conjecture has a near-900-page proof', 'Giả thuyết có lời chứng minh gần 900 trang', 'vi' ) );
t( 'en: mã thật (H200) bị mất vẫn là lỗi nặng', $hard_en( 'Nvidia ships the H200 chip to China this month', 'Nvidia giao chip mới cho Trung Quốc trong tháng này', 'vi' ) );
t( 'en: $1.5 billion -> 1,5 tỷ USD thì đạt', ! $hard_en( 'Strategy raised $1.5 billion to buy Bitcoin', 'Strategy huy động 1,5 tỷ USD để mua Bitcoin', 'vi' ) );
t( 'en: $1.5 billion -> 1,5 triệu USD là lỗi nặng', $hard_en( 'Strategy raised $1.5 billion to buy Bitcoin', 'Strategy huy động 1,5 triệu USD để mua Bitcoin', 'vi' ) );
t( 'en: chép nguyên câu tiếng Anh sang bản Việt là lỗi nặng', $hard_en( 'Bitcoin holders are selling their coins to new investors this week', 'Bitcoin holders are selling their coins to new investors this week', 'vi' ) );
t( 'nhận ra ngôn ngữ bài', DB_ML::guess_lang( 'Bitcoin holders are selling their coins to new investors this week, according to the data from Glassnode, and the trend is likely to continue into next month.' ) === 'en' && DB_ML::guess_lang( 'Người nắm giữ Bitcoin đang bán cho nhà đầu tư mới trong tuần này, theo dữ liệu của Glassnode.' ) === 'vi' );
