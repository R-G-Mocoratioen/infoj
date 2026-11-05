<?php
	requirePHPLib('judger');
	requirePHPLib('data');
	switch ($_GET['type']) {
		case 'problem':
			if (!validateUInt($_GET['id']) || !($problem = queryProblemBrief($_GET['id']))) {
				become404Page();
			}
			
			$visible = isProblemVisibleToUser($problem, $myUser);
			if (!$visible && $myUser != null) {
				$result = DB::query("select contest_id from contests_problems where problem_id = {$_GET['id']}");
				while (list($contest_id) = DB::fetch($result, MYSQLI_NUM)) {
					$contest = queryContest($contest_id);
					genMoreContestInfo($contest);
					if ($contest['cur_progress'] != CONTEST_NOT_STARTED && hasRegistered($myUser, $contest) && queryContestProblemRank($contest, $problem)) {
						$visible = true;
					}
				}
			}
			if (!$visible) {
				become404Page();
			}

			$id = $_GET['id'];
			
			try { dataStreamZip($problem, 'public', "problem_$id.zip"); }
			catch (RuntimeException $error) { becomeMsgPage('<p>题目数据尚未准备好，请稍后再试。</p>'); }
		case 'data':
			if (!validateUInt($_GET['id']) || !($problem = queryProblemBrief($_GET['id']))) {
				become404Page();
			}

			if( (!hasProblemPermission($myUser, $problem)) && ($problem['id'] != 260) ){
				become404Page();
			}

			$id = $_GET['id'];
			
			try { dataStreamZip($problem, 'full', "problemdata_$id.zip", (string)$id); }
			catch (RuntimeException $error) { becomeMsgPage('<p>题目数据尚未准备好，请稍后再试。</p>'); }
		case 'testlib.h':
			$file_name = "/opt/uoj/judger/uoj_judger/include/testlib.h";
			$download_name = "testlib.h";
			break;
		default:
			become404Page();
	}
	
	$finfo = finfo_open(FILEINFO_MIME);
	$mimetype = finfo_file($finfo, $file_name);
	if ($mimetype === false) {
		become404Page();
	}
	unset($finfo);
	
	header("X-Sendfile: $file_name");
	header("Content-type: $mimetype");
	header("Content-Disposition: attachment; filename=$download_name");
?>
