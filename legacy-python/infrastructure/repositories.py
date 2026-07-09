"""Infrastructure implementations for KodBox CalDAV server."""

import requests
import logging
from datetime import datetime, timezone, timedelta
from dateutil.relativedelta import relativedelta
from typing import List, Optional, Dict, Any
from icalendar import Calendar, Event
import uuid
import re
import html

from domain import Project, Task, ProjectRepository, CalendarRepository


class KodBoxRepository(ProjectRepository):
    """KodBox API implementation of ProjectRepository."""
    
    def __init__(self, base_url: str, access_token: str = "", username: str = "", password: str = "", filter_config=None):
        self.base_url = base_url.rstrip('/')
        self.access_token = access_token
        self.username = username
        self.password = password
        self.filter_config = filter_config  # FilterConfig instance
        self.session = requests.Session()
        self.logger = logging.getLogger(__name__)
        
        # Set up session headers for KodBox API
        self.session.headers.update({
            'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/138.0.0.0 Safari/537.36',
            'Accept': 'application/json, text/javascript, */*; q=0.01',
            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
            'X-Requested-With': 'XMLHttpRequest',
            'Cache-Control': 'no-cache',
            'Pragma': 'no-cache'
        })
        
        # Store CSRF token for API calls
        self.csrf_token = None
        
        # 不再支持预置 access_token，始终通过用户名密码登录获取
        if username and password:
            try:
                self.logger.info("开始登录获取 access token...")
                self._login_and_get_token()
            except Exception as e:
                self.logger.error(f"登录失败: {e}")
                raise
        else:
            raise ValueError("Username and password are required for authentication")
    
    def _should_include_task(self, task_data: Dict[str, Any]) -> bool:
        """Determine if task should be included based on filter configuration."""
        if not self.filter_config:
            return True  # No filtering if config not provided
            
        try:
            # Get current time in UTC (same timezone as KodBox timestamps)
            now = datetime.now(timezone.utc)
            
            # Calculate time range bounds
            past_bound = now - relativedelta(months=self.filter_config.past_months)
            future_bound = now + relativedelta(months=self.filter_config.future_months)
            
            # Check if task is completed and too old
            meta_info = task_data.get('metaInfo', {}) or {}
            if meta_info.get('taskCheck') == '1':  # Task is completed
                # Check taskFinishTime
                finish_time_str = meta_info.get('taskFinishTime')
                if finish_time_str:
                    try:
                        finish_time = datetime.fromtimestamp(int(finish_time_str), tz=timezone.utc)
                        completed_age_bound = now - relativedelta(months=self.filter_config.completed_task_age_months)
                        if finish_time < completed_age_bound:
                            self.logger.debug(f"Filtering out completed task {task_data.get('taskID')} finished at {finish_time}")
                            return False
                    except (ValueError, TypeError) as e:
                        self.logger.debug(f"Invalid taskFinishTime for task {task_data.get('taskID')}: {e}")
            
            # Check time range for tasks with time information
            task_times = []
            
            # Check timeFrom and timeTo
            if meta_info.get('timeFrom'):
                try:
                    task_times.append(datetime.fromtimestamp(int(meta_info['timeFrom']), tz=timezone.utc))
                except (ValueError, TypeError):
                    pass
                    
            if meta_info.get('timeTo'):
                try:
                    task_times.append(datetime.fromtimestamp(int(meta_info['timeTo']), tz=timezone.utc))
                except (ValueError, TypeError):
                    pass
            
            # If no task times, check create/modify time
            if not task_times:
                if task_data.get('createTime'):
                    try:
                        task_times.append(datetime.fromtimestamp(int(task_data['createTime']), tz=timezone.utc))
                    except (ValueError, TypeError):
                        pass
                        
                if task_data.get('modifyTime'):
                    try:
                        task_times.append(datetime.fromtimestamp(int(task_data['modifyTime']), tz=timezone.utc))
                    except (ValueError, TypeError):
                        pass
            
            # If we have task times, check if any falls within the range
            if task_times:
                for task_time in task_times:
                    if past_bound <= task_time <= future_bound:
                        return True
                
                # If no time falls within range, exclude the task
                self.logger.debug(f"Filtering out task {task_data.get('taskID')} outside time range")
                return False
            
            # If no time information at all, include the task
            return True
            
        except Exception as e:
            self.logger.warning(f"Error in task filtering for task {task_data.get('taskID')}: {e}")
            return True  # Include on error to be safe
    
    
    def _login_and_get_token(self):
        """Login with username/password to get access token and CSRF token."""
        try:
            # 使用官方文档的 API 端点格式获取 accessToken
            # 格式: http://server/?user/index/loginSubmit&name=[用户名]&password=[密码]
            login_url = f"{self.base_url}/?user/index/loginSubmit&name={self.username}&password={self.password}"
            
            self.logger.info(f"Attempting to login to KodBox with username: {self.username}")
            
            # 发送 GET 请求获取 accessToken (官方文档指定使用GET方法)
            response = self.session.get(login_url, timeout=30)
            response.raise_for_status()
            
            # 解析响应获取 accessToken
            data = response.json()
            
            if data.get('code') is True and 'info' in data:
                # 从 info 字段获取 accessToken
                self.access_token = data['info']
                
                # 从cookies中获取CSRF token (如果有的话)
                if 'CSRF_TOKEN' in response.cookies:
                    self.csrf_token = response.cookies['CSRF_TOKEN']
                    self.logger.info(f"Got CSRF token: {self.csrf_token}")
                
                self.logger.info(f"Successfully obtained access token from KodBox: {self.access_token[:20]}...")
                return True
            else:
                error_msg = f"Login failed - API response: {data}"
                self.logger.error(error_msg)
                raise Exception(error_msg)
                
        except Exception as e:
            self.logger.error(f"Failed to get access token: {e}")
            raise
    
    async def get_all_projects(self) -> List[Project]:
        """Fetch all projects from KodBox API using POST with correct format."""
        try:
            url = f"{self.base_url}/index.php"
            
            # 使用POST方式调用API，根据你提供的真实请求格式
            post_data = {
                'API_ROUTE': 'plugin/project/taskListSelf'
            }
            
            # 如果有CSRF token，添加它
            if self.csrf_token:
                post_data['CSRF_TOKEN'] = self.csrf_token
            
            self.logger.debug(f"Making POST request to {url} with data: {post_data}")
            response = self.session.post(url, data=post_data, timeout=30)
            response.raise_for_status()
            
            data = response.json()
            if not data.get('code') or 'data' not in data:
                self.logger.error(f"KodBox API error: {data}")
                return []
                
            # 解析真实的KodBox API响应结构
            api_data = data['data']
            tasks_data = api_data.get('task', {})
            projects_data = api_data.get('project', {})
            
            self.logger.info(f"Found {len(projects_data)} projects and {len(tasks_data)} tasks")
            
            projects_dict = {}
            
            # 首先处理项目数据
            for project_id, project_data in projects_data.items():
                projects_dict[project_id] = {
                    'id': project_id,
                    'name': project_data.get('name', f'项目 {project_id}'),
                    'description': project_data.get('desc', ''),
                    'tasks': [],
                    'raw_data': project_data
                }
            
            # 然后处理任务数据并分配到对应项目
            for task_id, task_data in tasks_data.items():
                project_id = task_data.get('projectID')
                if not project_id:
                    continue
                
                # Apply filtering logic
                if not self._should_include_task(task_data):
                    continue
                    
                # 如果项目不存在（可能数据不一致），创建临时项目
                if project_id not in projects_dict:
                    self.logger.warning(f"Task {task_id} belongs to unknown project {project_id}, creating temporary project")
                    projects_dict[project_id] = {
                        'id': project_id,
                        'name': f'项目 {project_id}',
                        'description': '',
                        'tasks': [],
                        'raw_data': {}
                    }
                
                # 将任务添加到对应项目
                try:
                    task = Task.from_kodbox_data(task_id, task_data, project_id)
                    projects_dict[project_id]['tasks'].append(task)
                except Exception as e:
                    self.logger.warning(f"Failed to parse task {task_id}: {e}")
                    continue
            
            # 转换为Project对象
            projects = []
            for project_id, project_info in projects_dict.items():
                # Extract timestamps from raw project data
                created_at = None
                modified_at = None
                raw_data = project_info.get('raw_data', {})
                
                if raw_data.get('createTime'):
                    try:
                        created_at = datetime.fromtimestamp(int(raw_data['createTime']))
                    except (ValueError, TypeError):
                        pass
                        
                if raw_data.get('modifyTime'):
                    try:
                        modified_at = datetime.fromtimestamp(int(raw_data['modifyTime']))
                    except (ValueError, TypeError):
                        pass
                
                project = Project(
                    id=project_id,
                    name=project_info['name'],
                    description=project_info['description'],
                    created_at=created_at,
                    modified_at=modified_at,
                    tasks=project_info['tasks']
                )
                projects.append(project)
                
            self.logger.info(f"Fetched {len(projects)} projects from KodBox")
            return projects
            
        except Exception as e:
            self.logger.error(f"Failed to fetch projects: {e}")
            raise
    
    async def get_project_by_id(self, project_id: str) -> Optional[Project]:
        """Get specific project by ID."""
        projects = await self.get_all_projects()
        for project in projects:
            if project.id == project_id:
                return project
        return None
    
    async def get_project_tasks(self, project_id: str) -> List[Task]:
        """Get tasks for a specific project. 
        
        Note: Tasks are now fetched together with projects in get_all_projects(),
        so this method is mainly for consistency with the interface.
        """
        try:
            # 任务数据已经通过 taskListSelf API 获取，这里返回空列表
            # 实际的任务数据会通过 get_all_projects() 中的逻辑处理
            self.logger.debug(f"get_project_tasks called for project {project_id} - tasks are fetched via taskListSelf API")
            return []
            
        except Exception as e:
            self.logger.error(f"Failed in get_project_tasks for project {project_id}: {e}")
            return []


class CalendarRepository(CalendarRepository):
    """iCalendar implementation of CalendarRepository."""
    
    def __init__(self):
        self.logger = logging.getLogger(__name__)
    
    def _html_to_text(self, html_content: str) -> str:
        """Convert HTML fragment to plain text."""
        if not html_content:
            return ""
        
        try:
            # Decode HTML entities first
            text = html.unescape(html_content)
            
            # Replace common HTML tags with appropriate text formatting
            # Convert <br>, <br/>, <br /> to newlines
            text = re.sub(r'<br\s*/?>', '\n', text, flags=re.IGNORECASE)
            
            # Convert <p> tags to double newlines (paragraph breaks)
            text = re.sub(r'<p[^>]*>', '\n\n', text, flags=re.IGNORECASE)
            text = re.sub(r'</p>', '', text, flags=re.IGNORECASE)
            
            # Convert <div> tags to newlines
            text = re.sub(r'<div[^>]*>', '\n', text, flags=re.IGNORECASE)
            text = re.sub(r'</div>', '', text, flags=re.IGNORECASE)
            
            # Preserve links by showing URL
            text = re.sub(r'<a[^>]*href=["\']([^"\']*)["\'][^>]*>(.*?)</a>', 
                         r'\2 (\1)', text, flags=re.IGNORECASE)
            
            # Remove all other HTML tags
            text = re.sub(r'<[^>]+>', '', text)
            
            # Clean up whitespace
            # Replace multiple consecutive newlines with at most 2
            text = re.sub(r'\n{3,}', '\n\n', text)
            
            # Remove leading/trailing whitespace from each line
            lines = [line.strip() for line in text.split('\n')]
            text = '\n'.join(lines)
            
            # Remove leading/trailing whitespace from entire text
            text = text.strip()
            
            return text
            
        except Exception as e:
            self.logger.warning(f"Failed to convert HTML to text: {e}")
            # Fallback: just remove HTML tags
            return re.sub(r'<[^>]+>', '', html_content or "").strip()
    
    def _add_alarms_to_event(self, event, task: Task) -> None:
        """Add alarm/reminder components to the event based on task properties."""
        try:
            from icalendar import Alarm
            
            # Debug logging
            self.logger.debug(f"Adding alarms for task {task.id}: priority={task.priority}, start_time={task.start_time}, end_time={task.end_time}")
            
            # Determine reminder times based on priority
            reminder_minutes = []
            
            if task.priority:
                if task.priority.value in ['very-hight', 'hight']:  # 非常紧急 or 紧急
                    # High priority: multiple reminders
                    reminder_minutes = [0, 15, 60, 1440]  # 0min, 15min, 1hr, 1day before
                elif task.priority.value == 'normal':  # 普通
                    # Normal priority: standard reminder
                    reminder_minutes = [15, 60]  # 15min, 1hr before
                elif task.priority.value in ['low', 'very-low']:  # 较低 or 最低
                    # Low priority: minimal reminder
                    reminder_minutes = [60]  # 1hr before
            else:
                # No priority set: default reminder
                reminder_minutes = [15]  # 15min before
                self.logger.debug(f"No priority set for task {task.id}, using default reminder: {reminder_minutes}")
            
            self.logger.debug(f"Task {task.id} reminder_minutes: {reminder_minutes}")
            
            # Add reminders based on available time information
            if task.start_time and task.end_time:
                # Case 1: Both start and end times - timed event
                china_tz = timezone(timedelta(hours=8))
                
                for minutes in reminder_minutes:
                    alarm = Alarm()
                    
                    # Set alarm action based on priority - high priority gets AUDIO alarms
                    if task.priority and task.priority.value in ['very-hight', 'hight']:
                        # High priority: use AUDIO alarm for important reminder (like alarm clock)
                        alarm.add('action', 'AUDIO')
                        # For AUDIO alarms, we can add a sound file (optional)
                        # alarm.add('attach', 'Basso')  # macOS sound name
                    else:
                        # Normal/low priority: use DISPLAY alarm (notification only)
                        alarm.add('action', 'DISPLAY')
                    
                    # For timed events, use relative trigger (timedelta)
                    if minutes == 0:
                        # At event start time
                        trigger_delta = timedelta(minutes=0)
                    else:
                        # Before event start time
                        trigger_delta = timedelta(minutes=-minutes)
                    
                    alarm.add('trigger', trigger_delta)
                    
                    # Add alarm to event
                    event.add_component(alarm)
                    
                    self.logger.debug(f"Added {minutes}-minute reminder for timed event task {task.id}")
                    
            elif task.start_time or task.end_time:
                # Case 2: All-day event (single day, multi-day, or date-only task)
                china_tz = timezone(timedelta(hours=8))
                
                for minutes in reminder_minutes:
                    alarm = Alarm()
                    
                    # Set alarm action based on priority - high priority gets AUDIO alarms
                    if task.priority and task.priority.value in ['very-hight', 'hight']:
                        # High priority: use AUDIO alarm for important reminder (like alarm clock)
                        alarm.add('action', 'AUDIO')
                        # For AUDIO alarms, we can add a sound file (optional)
                        # alarm.add('attach', 'Basso')  # macOS sound name
                    else:
                        # Normal/low priority: use DISPLAY alarm (notification only)
                        alarm.add('action', 'DISPLAY')
                    
                    # For all-day events, set reminder at 9:00 AM on the event day (or days before)
                    event_datetime = task.start_time or task.end_time
                    event_date = event_datetime.astimezone(china_tz).date()
                    
                    if minutes == 0:
                        # At 9:00 AM on event day
                        trigger_time = datetime.combine(event_date, datetime.min.time().replace(hour=9)).replace(tzinfo=china_tz)
                    else:
                        # Calculate days before and set at 9:00 AM
                        days_before = minutes // 1440
                        remaining_minutes = minutes % 1440
                        
                        if days_before > 0:
                            # X days before at 9:00 AM
                            target_date = event_date - timedelta(days=days_before)
                            trigger_time = datetime.combine(target_date, datetime.min.time().replace(hour=9)).replace(tzinfo=china_tz)
                        else:
                            # Same day, X minutes before 9:00 AM
                            base_time = datetime.combine(event_date, datetime.min.time().replace(hour=9)).replace(tzinfo=china_tz)
                            trigger_time = base_time - timedelta(minutes=remaining_minutes)
                    
                    # Use absolute trigger time for all-day events
                    alarm.add('trigger', trigger_time)
                    
                    # Add alarm to event
                    event.add_component(alarm)
                    
                    self.logger.debug(f"Added {minutes}-minute reminder for all-day event task {task.id}")
            else:
                # Case 3: No time information - skip alarms
                self.logger.debug(f"Task {task.id} has no time information, skipping alarms")
            
        except Exception as e:
            self.logger.warning(f"Failed to add alarms for task {task.id}: {e}")
    
    async def get_calendar_data(self, project: Project) -> str:
        """Generate iCalendar data for entire project."""
        try:
            cal = Calendar()
            cal.add('prodid', '-//KodBox CalDAV Server//kodbox_caldav//EN')
            cal.add('version', '2.0')
            cal.add('calscale', 'GREGORIAN')
            cal.add('method', 'PUBLISH')
            cal.add('x-wr-calname', project.name)
            
            if project.description:
                cal.add('x-wr-caldesc', project.description)
            
            # Add all tasks as events (including completed ones for CalDAV clients)
            for task in project.tasks:
                event = self._create_event_from_task(task, project)
                if event:
                    cal.add_component(event)
            
            return cal.to_ical().decode('utf-8')
            
        except Exception as e:
            self.logger.error(f"Failed to generate calendar for project {project.id}: {e}")
            raise
    
    async def get_task_calendar_data(self, task: Task, project: Project) -> str:
        """Generate iCalendar data for single task."""
        try:
            cal = Calendar()
            cal.add('prodid', '-//KodBox CalDAV Server//kodbox_caldav//EN')
            cal.add('version', '2.0')
            cal.add('calscale', 'GREGORIAN')
            cal.add('method', 'PUBLISH')
            cal.add('x-wr-calname', f'{project.name} - {task.name}')
            
            event = self._create_event_from_task(task, project)
            if event:
                cal.add_component(event)
            
            return cal.to_ical().decode('utf-8')
            
        except Exception as e:
            self.logger.error(f"Failed to generate calendar for task {task.id}: {e}")
            raise
    
    def _create_event_from_task(self, task: Task, project: Project) -> Optional[Event]:
        """Create iCalendar event from task."""
        try:
            event = Event()
            
            # Basic event info
            event.add('uid', f'kodbox-task-{task.id}@kodbox.local')
            event.add('summary', task.name)
            
            # Set event priority for important reminders (affects alarm behavior)
            if task.priority:
                if task.priority.value in ['very-hight', 'hight']:  # 非常紧急 or 紧急
                    event.add('priority', 1)  # High priority (1-4 = high)
                elif task.priority.value == 'normal':  # 普通
                    event.add('priority', 5)  # Normal priority (5 = normal)
                elif task.priority.value in ['low', 'very-low']:  # 较低 or 最低
                    event.add('priority', 9)  # Low priority (6-9 = low)
            else:
                # No priority set: default to normal
                event.add('priority', 5)  # Normal priority
            
            # Description - convert HTML to plain text
            description = ""
            if task.description:
                description = self._html_to_text(task.description)
            
            if description:
                event.add('description', description)
            
            # Time information
            china_tz = timezone(timedelta(hours=8))
            
            # Check if this should be an all-day event
            # An event is all-day if:
            # 1. Only one of start_time or end_time is set, OR
            # 2. Task has time range but timeMinute is not "show" (only date, no specific time)
            is_all_day = ((task.start_time and not task.end_time) or 
                         (task.end_time and not task.start_time) or
                         (task.start_time and task.end_time and not task.has_specific_time))
            
            if is_all_day:
                # All-day event
                from icalendar import vDatetime, vDate
                
                if task.start_time and task.end_time and not task.has_specific_time:
                    # Multi-day all-day event: has both start and end dates but no specific time
                    start_china = task.start_time.astimezone(china_tz)
                    end_china = task.end_time.astimezone(china_tz)
                    
                    start_date = start_china.date()
                    end_date = end_china.date()
                    
                    event.add('dtstart', vDate(start_date))
                    event['dtstart'].params['VALUE'] = 'DATE'
                    
                    # For multi-day all-day events, end date should be the day after the actual end date per RFC5545
                    next_day = end_date + timedelta(days=1)
                    event.add('dtend', vDate(next_day))
                    event['dtend'].params['VALUE'] = 'DATE'
                else:
                    # Single-day all-day event: only one of start_time or end_time is set
                    task_datetime = task.start_time or task.end_time
                    china_datetime = task_datetime.astimezone(china_tz)
                    event_date = china_datetime.date()
                    
                    event.add('dtstart', vDate(event_date))
                    event['dtstart'].params['VALUE'] = 'DATE'
                    
                    # End date should be the day after for single-day all-day events per RFC5545
                    next_day = event_date + timedelta(days=1)
                    event.add('dtend', vDate(next_day))
                    event['dtend'].params['VALUE'] = 'DATE'
                
                # Add additional properties that some clients require for all-day events
                event.add('transp', 'TRANSPARENT')  # Mark as free time (not busy)
                event.add('class', 'PUBLIC')  # Mark as public event
                event.add('status', 'CONFIRMED')  # Event status
                event.add('sequence', 0)  # Version number
            elif task.start_time and task.end_time:
                # Timed event: both start and end times are set
                # Ensure both times have timezone info (China timezone)
                # Since KodBox timestamps are now in UTC, convert them properly
                if task.start_time.tzinfo is None:
                    # This shouldn't happen now, but handle it just in case
                    start_time = task.start_time.replace(tzinfo=timezone.utc).astimezone(china_tz)
                else:
                    start_time = task.start_time.astimezone(china_tz)
                
                if task.end_time.tzinfo is None:
                    # This shouldn't happen now, but handle it just in case
                    end_time = task.end_time.replace(tzinfo=timezone.utc).astimezone(china_tz)
                else:
                    end_time = task.end_time.astimezone(china_tz)
                
                event.add('dtstart', start_time)
                event.add('dtend', end_time)
                
                # Add standard properties for timed events
                event.add('transp', 'OPAQUE')  # Mark as busy time
                event.add('class', 'PUBLIC')   # Mark as public event
                event.add('status', 'CONFIRMED')  # Event status
                event.add('sequence', 0)  # Version number
            
            # Creation and modification times
            if task.created_at:
                # created_at is now timezone-aware UTC, convert to China timezone
                if task.created_at.tzinfo is None:
                    created_time = task.created_at.replace(tzinfo=timezone.utc).astimezone(china_tz)
                else:
                    created_time = task.created_at.astimezone(china_tz)
                event.add('created', created_time)
            
            if task.modified_at:
                # modified_at is now timezone-aware UTC, convert to China timezone
                if task.modified_at.tzinfo is None:
                    modified_time = task.modified_at.replace(tzinfo=timezone.utc).astimezone(china_tz)
                else:
                    modified_time = task.modified_at.astimezone(china_tz)
                event.add('last-modified', modified_time)
            
            # Always set dtstamp to current time
            event.add('dtstamp', datetime.now(china_tz))
            
            # Add reminders based on task priority and time settings
            self._add_alarms_to_event(event, task)
            
            return event
            
        except Exception as e:
            self.logger.error(f"Failed to create event for task {task.id}: {e}")
            return None