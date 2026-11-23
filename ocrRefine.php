<?php
// 修正「框太小」的區塊（ocrBlocks.php 用，也可單獨測試）。
// 問題：OCR（Chandra）對很長的多欄段落，文字抓得全，但框只畫到前面幾欄，後面的欄位沒被框到。
// 做法：用「每個字平均占多大面積」判斷哪些區塊的框明顯太小，再依影像的墨跡把框朝文字延伸的方向擴大：
//   直排（框比較高）往左右擴，橫排（框比較寬）往上下擴；遇到鄰近區塊、出現一段空白、或面積已夠放下這些字就停。
// 擴過的區塊標 "bbox_est": true，原本的框存在 "bbox_raw"，畫面上用虛線表示「範圍是推估的」。文字內容不會改動。
require_once __DIR__ . '/ocrCut.php';

function ft_text_len($t) { return mb_strlen(preg_replace('/\s+/u', '', (string)$t)); }

// Otsu：讓「深」「淺」兩群類間變異最大的灰階值（每 4 個像素取一個樣）
function ft_otsu($img, $w, $h) {
  $hist = array_fill(0, 256, 0); $n = 0;
  for ($y = 0; $y < $h; $y += 2) for ($x = 0; $x < $w; $x += 2) {
    $c = imagecolorat($img, $x, $y); $g = (int)((($c >> 16) & 255) * 0.299 + (($c >> 8) & 255) * 0.587 + ($c & 255) * 0.114); $hist[$g]++; $n++;
  }
  $sum = 0; for ($i = 0; $i < 256; $i++) $sum += $i * $hist[$i];
  $wB = 0; $sumB = 0; $max = -1; $thr = 110;
  for ($i = 0; $i < 256; $i++) {
    $wB += $hist[$i]; if ($wB == 0) continue;
    $wF = $n - $wB; if ($wF == 0) break;
    $sumB += $i * $hist[$i]; $mB = $sumB / $wB; $mF = ($sum - $sumB) / $wF;
    $v = $wB * $wF * ($mB - $mF) * ($mB - $mF);
    if ($v > $max) { $max = $v; $thr = $i; }
  }
  return $thr;
}

// 在 [lo,hi] 這條帶子裡，第 $pos 欄（axis='x'）或第 $pos 列（axis='y'）的深色像素比例
function ft_line_ink($img, $thr, $axis, $pos, $lo, $hi) {
  $d = 0; $n = 0;
  for ($t = $lo; $t <= $hi; $t++) {
    $c = $axis === 'x' ? imagecolorat($img, $pos, $t) : imagecolorat($img, $t, $pos);
    $g = (($c >> 16) & 255) * 0.299 + (($c >> 8) & 255) * 0.587 + ($c & 255) * 0.114;
    if ($g < $thr) $d++; $n++;
  }
  return $n ? $d / $n : 0;
}

// 沿 axis 往 dir（-1 或 +1）從 $start 擴張：回傳「最後一個有墨跡」的位置。$limit 是不能越過的邊界，$maxSteps 是步數上限。
function ft_extend($img, $thr, $axis, $lo, $hi, $start, $dir, $limit, $gapMax, $maxSteps) {
  $last = $start; $run = 0; $pos = $start;
  for ($i = 0; $i < $maxSteps; $i++) {
    $pos += $dir;
    if (($dir < 0 && $pos <= $limit) || ($dir > 0 && $pos >= $limit)) break;
    if (ft_line_ink($img, $thr, $axis, $pos, $lo, $hi) >= 0.04) { $last = $pos; $run = 0; }
    elseif (++$run >= $gapMax) break;
  }
  return $last;
}

// 回傳修正了幾個區塊。$blocks 以參照傳入並直接改寫 bbox。
function ft_refine(&$blocks, $bytes, $W, $H) {
  if (!function_exists('imagecreatefromstring')) return 0;
  $dens = [];
  foreach ($blocks as $b) {
    $n = ft_text_len($b['text']);
    if (!in_array($b['label'], ['Text', 'List-Group', 'Footnote'], true) || $n < 8) continue;
    $a = ft_area($b['bbox']);
    if ($a > 0) $dens[] = $a / $n;
  }
  if (count($dens) < 3) return 0;
  sort($dens); $med = $dens[(int)(count($dens) / 2)]; // 每個字平均占的面積（像素²）
  $cands = [];
  foreach ($blocks as $i => $b) {
    $n = ft_text_len($b['text']); $a = ft_area($b['bbox']);
    if (in_array($b['label'], ['Text', 'List-Group', 'Footnote'], true) && $n >= 20 && $a > 0 && $a / $n < 0.6 * $med) $cands[] = $i;
  }
  if (!$cands) return 0;

  $im = @imagecreatefromstring($bytes);
  if (!$im) return 0;
  $k = min(1.0, 1400 / max($W, $H)); $sw = max(1, (int)round($W * $k)); $sh = max(1, (int)round($H * $k));
  $small = imagecreatetruecolor($sw, $sh); imagecopyresampled($small, $im, 0, 0, 0, 0, $sw, $sh, $W, $H); imagedestroy($im);
  $thr = ft_otsu($small, $sw, $sh);
  $charPx = max(4, (int)round(sqrt($med) * $k)); // 一個字的邊長（縮小後的像素）
  $gapMax = max(3, (int)round($charPx * 1.0));
  $done = 0;

  foreach ($cands as $i) {
    $b = $blocks[$i]; $n = ft_text_len($b['text']);
    list($x0, $y0, $x1, $y1) = array_map(function ($v) use ($k) { return (int)round($v * $k); }, $b['bbox']);
    $x0 = max(0, min($sw - 1, $x0)); $x1 = max(0, min($sw - 1, $x1)); $y0 = max(0, min($sh - 1, $y0)); $y1 = max(0, min($sh - 1, $y1));
    $w = $x1 - $x0; $h = $y1 - $y0; if ($w < 2 || $h < 2) continue;
    $budget = 1.15 * $n * $med * $k * $k; // 放得下這些字所需的面積（含一點餘裕）
    $vertical = $h >= $w; // 直排：欄往左右長；橫排：列往上下長
    // 鄰近區塊（在擴張方向上、且和這個區塊的帶子有明顯重疊）當作邊界
    $lim = [-1 => 0, 1 => $vertical ? $sw - 1 : $sh - 1];
    foreach ($blocks as $j => $o) {
      if ($j === $i || $o['label'] === 'Page-Header' || $o['label'] === 'Page-Footer') continue;
      list($ox0, $oy0, $ox1, $oy1) = array_map(function ($v) use ($k) { return $v * $k; }, $o['bbox']);
      if ($vertical) {
        $ov = min($y1, $oy1) - max($y0, $oy0); if ($ov < 0.3 * $h) continue;
        if ($ox1 <= $x0 + 2) $lim[-1] = max($lim[-1], $ox1); elseif ($ox0 >= $x1 - 2) $lim[1] = min($lim[1], $ox0);
      } else {
        $ov = min($x1, $ox1) - max($x0, $ox0); if ($ov < 0.3 * $w) continue;
        if ($oy1 <= $y0 + 2) $lim[-1] = max($lim[-1], $oy1); elseif ($oy0 >= $y1 - 2) $lim[1] = min($lim[1], $oy0);
      }
    }
    $nx0 = $x0; $nx1 = $x1; $ny0 = $y0; $ny1 = $y1;
    if ($vertical) { // 先往左（直排的欄由右往左接續），不夠再往右
      $lo = $y0 + (int)(0.05 * $h); $hi = $y1 - (int)(0.05 * $h);
      $maxSteps = (int)max(0, ($budget / max(1, $h)) - $w) + $gapMax;
      $nx0 = ft_extend($small, $thr, 'x', $lo, $hi, $x0, -1, $lim[-1], $gapMax, $maxSteps);
      if (($nx1 - $nx0) * $h < $budget / 1.15 * 0.9) $nx1 = ft_extend($small, $thr, 'x', $lo, $hi, $x1, 1, $lim[1], $gapMax, (int)max(0, ($budget / max(1, $h)) - ($nx1 - $nx0)) + $gapMax);
    } else { // 橫排：先往下，不夠再往上
      $lo = $x0 + (int)(0.05 * $w); $hi = $x1 - (int)(0.05 * $w);
      $maxSteps = (int)max(0, ($budget / max(1, $w)) - $h) + $gapMax;
      $ny1 = ft_extend($small, $thr, 'y', $lo, $hi, $y1, 1, $lim[1], $gapMax, $maxSteps);
      if (($ny1 - $ny0) * $w < $budget / 1.15 * 0.9) $ny0 = ft_extend($small, $thr, 'y', $lo, $hi, $y0, -1, $lim[-1], $gapMax, (int)max(0, ($budget / max(1, $w)) - ($ny1 - $ny0)) + $gapMax);
    }
    if ($nx0 === $x0 && $nx1 === $x1 && $ny0 === $y0 && $ny1 === $y1) continue; // 沒有可擴的
    $blocks[$i]['bbox_raw'] = $b['bbox'];
    $blocks[$i]['bbox'] = [max(0, (int)round($nx0 / $k)), max(0, (int)round($ny0 / $k)), min($W, (int)round($nx1 / $k)), min($H, (int)round($ny1 / $k))];
    $blocks[$i]['bbox_est'] = true;
    $done++;
  }
  imagedestroy($small);
  return $done;
}

// 模型偶爾會「卡住」，同一句話重複輸出上千次（例如「各縣局」重複 1,500 次，單頁要跑三分鐘）。
// 同一段（2～30 字、含漢字）連續重複 5 次以上就只留一份，並標 "loop_trimmed": true；原文字數記在 "loop_chars"。
function ft_trim_loops(&$blocks) {
  $n = 0;
  foreach ($blocks as $i => $b) {
    $t = (string)($b['text'] ?? '');
    if (mb_strlen($t) < 30) continue;
    // 只處理「重複 8 次以上、且整段超過 60 字」的：避免誤傷「一一一一」「……」這類真的有的裝飾字
    $new = preg_replace_callback('/((?=[^\n]*\p{Han})[^\n]{2,30}\n?)\1{7,}/u', function ($m) { return mb_strlen($m[0]) >= 60 ? $m[1] : $m[0]; }, $t);
    if ($new !== null && $new !== $t) {
      $blocks[$i]['text'] = rtrim($new); $blocks[$i]['loop_trimmed'] = true; $blocks[$i]['loop_chars'] = mb_strlen($t); $n++;
    }
  }
  return $n;
}
