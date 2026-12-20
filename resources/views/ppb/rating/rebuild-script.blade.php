<script>
function updateLatestMonthlyRating(){
 var btn=document.getElementById('updateLatestRatingBtn');
 if(!confirm('確定要更新最新月份的分析師評級嗎？'))return;
 btn.disabled=true;btn.innerText='更新中...';
 var xhr=new XMLHttpRequest();xhr.open('POST',{{ Illuminate\Support\Js::from(route('ppb.rating.rebuild')) }},true);
 xhr.setRequestHeader('X-CSRF-TOKEN',{{ Illuminate\Support\Js::from(csrf_token()) }});xhr.setRequestHeader('Accept','application/json');
 function restore(){btn.disabled=false;btn.innerText='更新當月評級';}
 xhr.onload=function(){restore();if(![200,207,422,500].includes(xhr.status)){alert('更新失敗，HTTP 狀態：'+xhr.status);return;}var res;
 try{res=JSON.parse(xhr.responseText);}catch(e){alert('更新失敗：回傳格式錯誤');return;}
 if(xhr.status!==200||res.code!=1){alert(res.msg||'更新失敗');return;}alert(res.msg||'更新完成');window.location.href={{ Illuminate\Support\Js::from($ratingReturnUrl) }};};
 xhr.onerror=function(){restore();alert('更新失敗：網路錯誤');};xhr.send();
}
</script>
