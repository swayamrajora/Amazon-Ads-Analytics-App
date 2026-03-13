<?php
include 'config/db.php';

ensureMonthlyAdsCategoryColumn($conn);
?>

<h2>MOM Analysis</h2>

<form method="GET">

SKU:
<select name="sku">

<?php

$q=mysqli_query($conn,"SELECT DISTINCT sku FROM monthly_ads");

while($r=mysqli_fetch_assoc($q)){
echo "<option>".$r['sku']."</option>";
}

?>

</select>

Month 1:
<select name="m1">

<?php

$q=mysqli_query($conn,"SELECT DISTINCT month_name FROM monthly_ads");

while($r=mysqli_fetch_assoc($q)){
echo "<option>".$r['month_name']."</option>";
}

?>

</select>

Month 2:
<select name="m2">

<?php

$q=mysqli_query($conn,"SELECT DISTINCT month_name FROM monthly_ads");

while($r=mysqli_fetch_assoc($q)){
echo "<option>".$r['month_name']."</option>";
}

?>

</select>

<button type="submit">Analyze</button>

</form>

<hr>

<?php

if(isset($_GET['sku'])){

$sku=$_GET['sku'];
$m1=$_GET['m1'];
$m2=$_GET['m2'];

$q1=mysqli_query($conn,"SELECT * FROM monthly_ads WHERE sku='$sku' AND month_name='$m1'");
$q2=mysqli_query($conn,"SELECT * FROM monthly_ads WHERE sku='$sku' AND month_name='$m2'");

$d1=mysqli_fetch_assoc($q1);
$d2=mysqli_fetch_assoc($q2);

function growth($a,$b){

if($a==0) return 0;

return round((($b-$a)/$a)*100,2);

}

?>

<table border="1" cellpadding="10">

<tr>
<th>Metric</th>
<th><?php echo $m1 ?></th>
<th><?php echo $m2 ?></th>
<th>Growth %</th>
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

<tr>
<td>ACOS</td>
<td><?php echo $d1['acos'] ?>%</td>
<td><?php echo $d2['acos'] ?>%</td>
<td><?php echo growth($d1['acos'],$d2['acos']) ?>%</td>
</tr>

<tr>
<td>CTR</td>
<td><?php echo $d1['ctr'] ?>%</td>
<td><?php echo $d2['ctr'] ?>%</td>
<td><?php echo growth($d1['ctr'],$d2['ctr']) ?>%</td>
</tr>

</table>

<?php

}

?>
