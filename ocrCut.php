<?php
// 分段辨識的切縫位置（ocrBlocks.php 用，也可單獨測試）。
// 在影像中間（高度 35%～70%）找「深色像素最少」的橫條，並取該空白帶的中央；
// 深色的門檻用 Otsu 法依這張影像自己決定（掃描影像的紙色、陰影各不相同，不能用固定灰階值）。
function ft_find_cut($im, $W, $H) {
  $sw = 400; $sh = max(60, (int)round($H * $sw / max(1, $W)));
  $small = imagecreatetruecolor($sw, $sh);
  imagecopyresampled($small, $im, 0, 0, 0, 0, $sw, $sh, $W, $H);
  $x0 = (int)($sw * 0.08); $x1 = (int)($sw * 0.92); // 左右邊緣常有掃描陰影，不計
  $gray = []; $hist = array_fill(0, 256, 0); $total = 0;
  for ($y = 0; $y < $sh; $y++) {
    for ($x = $x0; $x < $x1; $x++) {
      $c = imagecolorat($small, $x, $y);
      $g = (int)((($c >> 16) & 255) * 0.299 + (($c >> 8) & 255) * 0.587 + ($c & 255) * 0.114);
      $gray[$y][$x] = $g; $hist[$g]++; $total++;
    }
  }
  imagedestroy($small);
  // Otsu：讓「深」「淺」兩群的類間變異最大的灰階值
  $sum = 0; for ($i = 0; $i < 256; $i++) $sum += $i * $hist[$i];
  $wB = 0; $sumB = 0; $maxVar = -1; $thr = 110;
  for ($i = 0; $i < 256; $i++) {
    $wB += $hist[$i]; if ($wB == 0) continue;
    $wF = $total - $wB; if ($wF == 0) break;
    $sumB += $i * $hist[$i];
    $mB = $sumB / $wB; $mF = ($sum - $sumB) / $wF;
    $var = $wB * $wF * ($mB - $mF) * ($mB - $mF);
    if ($var > $maxVar) { $maxVar = $var; $thr = $i; }
  }
  $ink = [];
  for ($y = 0; $y < $sh; $y++) {
    $d = 0; for ($x = $x0; $x < $x1; $x++) if ($gray[$y][$x] < $thr) $d++;
    $ink[$y] = $d / max(1, $x1 - $x0);
  }
  $lo = (int)($sh * 0.35); $hi = (int)($sh * 0.70); $best = null; $bestY = (int)($sh / 2);
  for ($y = $lo; $y <= $hi; $y++) {
    $score = $ink[$y] + 0.1 * abs($y - $sh / 2) / $sh; // 同樣空白時，稍微偏好靠近中間
    if ($best === null || $score < $best) { $best = $score; $bestY = $y; }
  }
  // 把「最空白的那一列」擴成整條空白帶（深色比例不超過最小值多少），取中央當切縫
  $limit = $ink[$bestY] + 0.02; $a = $bestY; $b = $bestY;
  while ($a - 1 >= $lo && $ink[$a - 1] <= $limit) $a--;
  while ($b + 1 <= $hi && $ink[$b + 1] <= $limit) $b++;
  return (int)round((($a + $b) / 2 + 0.5) / $sh * $H);
}

function ft_area($b) { return max(0, $b[2] - $b[0]) * max(0, $b[3] - $b[1]); }
