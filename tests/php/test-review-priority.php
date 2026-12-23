<?php
// Thứ tự kiểm tra bản dịch (multilang/includes/review.php: held_priority): bài bị giữ đi trước, bản en trước nhất.
$db_hp = function ( $type, $lang, $applied, $rush = false ) { return DB_ML_Review::held_priority( $type, $lang, $applied, $rush, 20 ); };
eq( 'bài vừa sửa: làm ngay', 1, $db_hp( 'post', 'ja', false, true ) );
t( 'bản en bị giữ trước ngôn ngữ khác', $db_hp( 'post', 'en', false ) < $db_hp( 'post', 'ja', false ) );
t( 'bài bị giữ dưới 10: bộ xếp nhóm giữ nguyên', $db_hp( 'post', 'ja', false ) < 10 );
eq( 'bài đã hiện trên trang: mức thường', 20, $db_hp( 'post', 'en', true ) );
eq( 'dữ liệu: mức thường', 20, $db_hp( 'data', 'en', true ) );
eq( 'chữ giao diện: mức thường', 20, $db_hp( 'string', 'ja', false ) );
