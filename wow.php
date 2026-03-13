<?php
include 'config/db.php';
?>

<h2>WOW Analysis</h2>

<form method="GET">

SKU:
<select name="sku">

<?php

$q=mysqli_query($conn,"SELECT DISTINCT sku FROM weekly_ads");

while($r=mysqli_fetch_assoc($q)){
echo "<option>".$r['sku']."</option>";
}

?>

</select>

Week 1:
<input type="text" name="w1">

Week 2:
<input type="text" name="w2">

<button type="submit">Analyze</button>

</form>

<?php

if(isset($_GET['sku'])){

$sku=$_GET['sku'];
$w1=$_GET['w1'];
$w2=$_GET['w2'];

$q1=mysqli_query($conn,"SELECT * FROM weekly_ads WHERE sku='$sku' AND week_range='$w1'");
$q2=mysqli_query($conn,"SELECT * FROM weekly_ads WHERE sku='$sku' AND week_range='$w2'");

$d1=mysqli_fetch_assoc($q1);
$d2=mysqli_fetch_assoc($q2);

function growth($a,$b){
if($a==0) return 0;
return round((($b-$a)/$a)*100,2);
}

?>

<table border="1">

<tr>
<th>Metric</th>
<th><?php echo $w1 ?></th>
<th><?php echo $w2 ?></th>
<th>Growth</th>
</tr>

<tr>
<td>Spend</td>
<td><?php echo $d1['spend'] ?></td>
<td><?php echo $d2['spend'] ?></td>
<td><?php echo growth($d1['spend'],$d2['spend']) ?>%</td>
</tr>

<tr>
<td>Sales</td>
<td><?php echo $d1['sales'] ?></td>
<td><?php echo $d2['sales'] ?></td>
<td><?php echo growth($d1['sales'],$d2['sales']) ?>%</td>
</tr>

</table>

<?php

}

?>